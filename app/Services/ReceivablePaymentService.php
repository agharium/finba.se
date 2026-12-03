<?php

namespace App\Services;

use App\Enums\IncomePaymentMode;
use App\Enums\LoanStatus;
use App\Enums\LoanType;
use App\Enums\TransactionType;
use App\Exceptions\ReceivablePaymentException;
use App\Models\Loan;
use App\Models\Transaction;
use App\Models\User;
use App\Support\MoneyFormatter;

class ReceivablePaymentService
{
    public function __construct(
        private LoanBalanceService $balanceService,
    ) {}

    /**
     * @param  array<string, mixed>  $data
     */
    public function supports(FinancialAccountContext $context, array $data): bool
    {
        if (! $context->usesAccountsReceivable()) {
            return false;
        }

        if (($data['type'] ?? null) !== TransactionType::INCOME->value) {
            return false;
        }

        if (($data['payment_mode'] ?? IncomePaymentMode::NOW->value) === IncomePaymentMode::LATER->value) {
            return false;
        }

        if (blank($data['loan_id'] ?? null)) {
            return false;
        }

        $loan = Loan::query()
            ->where('financial_account_id', $context->account->id)
            ->find($data['loan_id']);

        return $loan?->type === LoanType::RECEIVABLE;
    }

    /**
     * @param  array<string, mixed>  $formData
     */
    public function registerPayment(FinancialAccountContext $context, Loan $loan, array $formData): Transaction
    {
        $payload = [
            'type' => TransactionType::INCOME->value,
            'payment_mode' => IncomePaymentMode::NOW->value,
            'amount' => $formData['amount'],
            'description' => $formData['description'] ?? null,
            'category_id' => $formData['category_id'] ?? null,
            'loan_id' => $loan->id,
            'status' => 'PAID',
            'date' => $formData['date'],
            ...$context->recordAttributes(),
        ];

        return $this->create(
            $context,
            $payload,
            app(TransactionService::class)->prepareAttributes($payload),
        );
    }

    public function paidAmountFor(FinancialAccountContext $context, Loan $loan): string
    {
        return $this->paidAmount($context, $loan);
    }

    public function remainingBalanceFor(FinancialAccountContext $context, Loan $loan): string
    {
        return $this->remainingBalance($context, $loan);
    }

    public function formatMoney(float|string|null $amount, ?User $user = null): string
    {
        return MoneyFormatter::format($amount, $user);
    }

    /**
     * @return array{
     *     original: string,
     *     received: string,
     *     remaining: string,
     * }
     */
    public function summaryFor(FinancialAccountContext $context, Loan $loan): array
    {
        $paid = $this->paidAmountFor($context, $loan);
        $user = $context->actor;

        return [
            'original' => $this->formatMoney($loan->original_amount, $user),
            'received' => $this->formatMoney($paid, $user),
            'remaining' => $this->formatMoney($this->remainingBalanceFor($context, $loan), $user),
        ];
    }

    /**
     * @param  array<string, mixed>  $data  Normalized form data.
     * @param  array<string, mixed>  $attributes  Persistable transaction attributes.
     */
    public function create(FinancialAccountContext $context, array $data, array $attributes): Transaction
    {
        return $context->write(function () use ($context, $data, $attributes): Transaction {
            $loan = $this->resolveReceivableLoan($context, $data);

            $amount = (float) ($data['amount'] ?? 0);

            if ($amount <= 0) {
                throw ReceivablePaymentException::amountRequired();
            }

            $this->assertPaymentWithinBalance($context, $loan, $amount);

            $transaction = Transaction::query()->create([...$attributes, 'loan_id' => $loan->id, ...$context->recordAttributes()]);

            $this->balanceService->closeIfFullyPaid($context, $loan);

            return $transaction;
        });
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function resolveReceivableLoan(FinancialAccountContext $context, array $data): Loan
    {
        $loan = Loan::query()
            ->where('financial_account_id', $context->account->id)
            ->find($data['loan_id'] ?? null);

        if ($loan === null) {
            throw ReceivablePaymentException::loanNotFound();
        }

        if ($loan->type !== LoanType::RECEIVABLE) {
            throw ReceivablePaymentException::invalidLoanType();
        }

        if ($loan->status !== LoanStatus::OPEN) {
            throw ReceivablePaymentException::loanNotOpen();
        }

        return $loan;
    }

    private function assertPaymentWithinBalance(FinancialAccountContext $context, Loan $loan, float $amount): void
    {
        $remaining = $this->remainingBalance($context, $loan);

        if (bccomp($this->formatAmount($amount), $remaining, 2) === 1) {
            throw ReceivablePaymentException::overpayment();
        }
    }

    private function paidAmount(FinancialAccountContext $context, Loan $loan): string
    {
        return $this->balanceService->repaidAmount($context, $loan);
    }

    private function remainingBalance(FinancialAccountContext $context, Loan $loan): string
    {
        return $this->balanceService->remainingBalance($context, $loan);
    }

    private function formatAmount(float|string|null $amount): string
    {
        return number_format((float) $amount, 2, '.', '');
    }
}
