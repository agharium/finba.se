<?php

namespace App\Services;

use App\Enums\LoanStatus;
use App\Enums\LoanType;
use App\Enums\TransactionType;
use App\Models\Loan;
use App\Support\InstallmentDistributor;

/**
 * Loan remaining balance is derived from actual Transactions only.
 * Commitments never reduce the balance by merely existing.
 */
class LoanBalanceService
{
    public function repaymentTransactionType(Loan $loan): TransactionType
    {
        return match ($loan->type) {
            LoanType::LENT, LoanType::RECEIVABLE => TransactionType::INCOME,
            LoanType::BORROWED => TransactionType::EXPENSE,
        };
    }

    public function originationTransactionType(Loan $loan): ?TransactionType
    {
        return match ($loan->type) {
            LoanType::LENT => TransactionType::EXPENSE,
            LoanType::BORROWED => TransactionType::INCOME,
            LoanType::RECEIVABLE => null,
        };
    }

    public function repaidAmount(FinancialAccountContext $context, Loan $loan): string
    {
        $context->assertRecord($loan);
        $repaid = $loan->transactions()
            ->where('type', $this->repaymentTransactionType($loan))
            ->where('status', 'PAID')
            ->sum('amount');

        return InstallmentDistributor::formatAmount($repaid);
    }

    public function remainingBalance(FinancialAccountContext $context, Loan $loan): string
    {
        return bcsub(
            InstallmentDistributor::formatAmount($loan->original_amount),
            $this->repaidAmount($context, $loan),
            2,
        );
    }

    public function closeIfFullyPaid(FinancialAccountContext $context, Loan $loan): void
    {
        $context->write(function () use ($context, $loan): void {
            $context->assertRecord($loan);
            $loan->refresh();

            if (bccomp($this->remainingBalance($context, $loan), '0.00', 2) <= 0) {
                $loan->update(['status' => LoanStatus::CLOSED]);
            }
        });
    }
}
