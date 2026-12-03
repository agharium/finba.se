<?php

namespace App\Services;

use App\Exceptions\CommitmentAllocationException;
use App\Models\Commitment;
use App\Models\Transaction;
use App\Support\InstallmentDistributor;
use Illuminate\Support\Collection;

class CommitmentAllocationService
{
    /**
     * Allocate part of a real Transaction toward satisfying a Commitment.
     * Never mutates the Transaction amount.
     */
    public function allocate(FinancialAccountContext $context, Commitment $commitment, Transaction $transaction, string|float|int $amount): void
    {
        $context->write(function () use ($context, $commitment, $transaction, $amount): void {
            $formatted = InstallmentDistributor::formatAmount($amount);

            if (bccomp($formatted, '0.00', 2) !== 1) {
                throw CommitmentAllocationException::amountRequired();
            }

            if ($commitment->financial_account_id !== $transaction->financial_account_id) {
                throw CommitmentAllocationException::ownershipMismatch();
            }

            $context->assertRecord($commitment);
            $context->assertRecord($transaction);
            $commitment->refresh();
            $transaction->refresh();

            if (
                filled($commitment->loan_id)
                && filled($transaction->loan_id)
                && $commitment->loan_id !== $transaction->loan_id
            ) {
                throw CommitmentAllocationException::loanMismatch();
            }

            $commitmentRemaining = $commitment->remainingAmount();

            if (bccomp($formatted, $commitmentRemaining, 2) === 1) {
                throw CommitmentAllocationException::exceedsCommitmentRemaining();
            }

            $transactionUnallocated = $this->unallocatedAmount($context, $transaction);

            if (bccomp($formatted, $transactionUnallocated, 2) === 1) {
                throw CommitmentAllocationException::exceedsTransactionUnallocated();
            }

            $existing = $commitment->transactions()
                ->where('transactions.id', $transaction->id)
                ->first();

            if ($existing !== null) {
                $newPivotAmount = bcadd(
                    InstallmentDistributor::formatAmount($existing->pivot->amount),
                    $formatted,
                    2,
                );

                $commitment->transactions()->updateExistingPivot($transaction->id, [
                    'amount' => $newPivotAmount,
                ]);

                return;
            }

            $commitment->transactions()->attach($transaction->id, [
                'amount' => $formatted,
            ]);
        });
    }

    public function unallocatedAmount(FinancialAccountContext $context, Transaction $transaction): string
    {
        $context->assertRecord($transaction);
        $allocated = $transaction->commitments()
            ->withTrashed()
            ->sum('commitment_transaction.amount');

        return bcsub(
            InstallmentDistributor::formatAmount($transaction->amount),
            InstallmentDistributor::formatAmount($allocated),
            2,
        );
    }

    /**
     * Explicit opt-in policy: waterfill earliest unsatisfied loan Commitments.
     *
     * Not used by LoanPaymentService::registerPayment — call this only when a
     * product flow deliberately chooses automatic distribution.
     *
     * @return Collection<int, array{commitment: Commitment, amount: string}>
     */
    public function allocateTowardLoan(FinancialAccountContext $context, Transaction $transaction, ?Commitment $preferred = null): Collection
    {
        $context->assertRecord($transaction);
        $transaction->refresh();
        if ($preferred !== null) {
            $context->assertRecord($preferred);
            $preferred->refresh();
        }

        if ($transaction->loan_id === null) {
            return collect();
        }

        return $context->write(function () use ($context, $transaction, $preferred): Collection {
            $allocations = collect();
            $remaining = $this->unallocatedAmount($context, $transaction);

            if (bccomp($remaining, '0.00', 2) !== 1) {
                return $allocations;
            }

            $commitments = Commitment::query()
                ->where('loan_id', $transaction->loan_id)
                ->whereNull('deleted_at')
                ->orderBy('sequence')
                ->orderBy('event_date')
                ->orderBy('id')
                ->get()
                ->filter(fn (Commitment $commitment): bool => ! $commitment->isSatisfied())
                ->values();

            if ($preferred !== null && ! $preferred->isSatisfied()) {
                $commitments = $commitments
                    ->reject(fn (Commitment $commitment): bool => $commitment->id === $preferred->id)
                    ->prepend($preferred)
                    ->values();
            }

            foreach ($commitments as $commitment) {
                if (bccomp($remaining, '0.00', 2) !== 1) {
                    break;
                }

                $apply = bccomp($remaining, $commitment->remainingAmount(), 2) === 1
                    ? $commitment->remainingAmount()
                    : $remaining;

                if (bccomp($apply, '0.00', 2) !== 1) {
                    continue;
                }

                $this->allocate($context, $commitment, $transaction, $apply);
                $allocations->push([
                    'commitment' => $commitment->fresh(),
                    'amount' => $apply,
                ]);
                $remaining = bcsub($remaining, $apply, 2);
            }

            return $allocations;
        });
    }
}
