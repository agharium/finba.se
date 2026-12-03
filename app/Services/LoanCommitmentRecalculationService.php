<?php

namespace App\Services;

use App\Models\Commitment;
use App\Models\Loan;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * Explicit policy for renegotiating future Loan Commitments after extra payments.
 *
 * Policy (redistributeRemainingEvenly):
 * - Never rewrite Transactions or historical allocations.
 * - Never rewrite satisfied Commitments.
 * - Soft-delete unsatisfied Commitments (including partially paid ones).
 * - Soft-deleted Commitments keep their allocation rows as historical facts;
 *   those allocations still count against the Transaction's allocated total.
 * - Recreate N new Commitments whose amounts sum exactly to the remaining Loan balance.
 *
 * Product may later offer alternate strategies (e.g. freeze partials); keep them as named methods here.
 */
class LoanCommitmentRecalculationService
{
    public function __construct(
        private LoanBalanceService $balanceService,
        private LoanCommitmentScheduleService $scheduleService,
    ) {}

    /**
     * @return Collection<int, Commitment>
     */
    public function redistributeRemainingEvenly(
        FinancialAccountContext $context,
        Loan $loan,
        int $installmentsCount,
        Carbon|string $firstDueDate,
    ): Collection {
        return $context->write(function () use ($context, $loan, $installmentsCount, $firstDueDate): Collection {
            $context->assertRecord($loan);
            $loan->refresh();
            $remaining = $this->balanceService->remainingBalance($context, $loan);
            if (bccomp($remaining, '0.00', 2) !== 1) {
                return collect();
            }

            $this->softDeleteUnsatisfiedCommitments($loan);

            return $this->scheduleService->generate(
                $context,
                $loan,
                $installmentsCount,
                $firstDueDate,
                $remaining,
            );
        });
    }

    private function softDeleteUnsatisfiedCommitments(Loan $loan): void
    {
        Commitment::query()
            ->where('loan_id', $loan->id)
            ->whereNull('deleted_at')
            ->orderBy('sequence')
            ->get()
            ->filter(fn (Commitment $commitment): bool => ! $commitment->isSatisfied())
            ->each(function (Commitment $commitment): void {
                $commitment->delete();
            });
    }
}
