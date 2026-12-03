<?php

namespace App\Services;

use App\Models\TitheCalculation;
use App\Models\Transaction;
use Carbon\CarbonInterface;
use Closure;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class TitheClosingService
{
    public function __construct(
        private ContributionClassification $classification,
        private TransactionService $transactions,
        private TitheBase $base,
    ) {}

    public function open(FinancialAccountContext $context, CarbonInterface $month, string $requestId): TitheCalculation
    {
        $requestId = strtolower($requestId);

        return $this->operate($context, 'OPENED', $requestId, null, ['month' => $month->format('Y-m')], function () use ($context, $month, $requestId): TitheCalculation {
            $start = $month->avoidMutation()->startOfMonth();
            $end = $start->avoidMutation()->endOfMonth();
            $items = $this->base->available($context, $start, $end)->orderBy('id')->lockForUpdate()->get();
            $base = $this->base->net($items);
            $due = $this->base->due($base);
            $this->require(bccomp($due, '0', 2) > 0, 'Não há dízimo a calcular sobre a base disponível.');
            $calculation = TitheCalculation::query()->create([
                ...$context->recordAttributes(), 'period_start' => $start, 'period_end' => $end,
                'base_amount' => $base, 'tithe_amount' => $due,
                'offering_target_amount' => '0.00', 'offering_paid_amount' => '0.00', 'firstfruits_amount' => '0.00',
            ]);
            $calculation->forceFill(['state' => 'OPEN'])->save();
            DB::table('tithe_calculation_items')->insert($items->map(fn (Transaction $item): array => [
                'tithe_calculation_id' => $calculation->id, 'transaction_id' => $item->id,
                'role' => $item->type->value === 'INCOME' ? 'INCOME' : 'DEDUCTION', 'amount' => $item->amount,
            ])->all());
            $this->audit($context, $calculation, 'OPENED', $requestId);

            return $calculation;
        });
    }

    public function suggestions(FinancialAccountContext $context, string $id): array
    {
        $calculation = $this->calculation($context, $id);
        if ($calculation->state !== 'OPEN') {
            return [];
        }

        return $this->candidates($context, $calculation)->whereDoesntHave('activeTitheDeliveries')
            ->latest('date')->orderBy('id')->limit(50)->get()
            ->mapWithKeys(fn (Transaction $transaction): array => [
                $transaction->id => $transaction->date->format('d/m/Y').' · '.$transaction->amount.' · '.$transaction->description,
            ])->all();
    }

    public function confirm(FinancialAccountContext $context, string $id, array $transactionIds, string $requestId): TitheCalculation
    {
        $id = strtolower($id);
        $requestId = strtolower($requestId);
        $this->require(collect($transactionIds)->every(fn ($key) => is_string($key) && Str::isUuid($key)), 'Selecione entregas válidas.');
        $transactionIds = array_values(array_unique(array_map('strtolower', $transactionIds)));
        sort($transactionIds, SORT_STRING);

        return $this->operate($context, 'CONFIRMED', $requestId, strtolower($id), ['transactions' => $transactionIds], function () use ($context, $id, $transactionIds, $requestId): TitheCalculation {
            $calculation = $this->calculation($context, $id, lock: true);
            $this->require($calculation->state === 'OPEN', 'O cálculo precisa estar aberto.');
            $released = $this->releaseInvalidAllocations($context, $calculation);
            $ids = $transactionIds;
            $entries = $this->candidates($context, $calculation)->whereKey($ids)
                ->whereDoesntHave('activeTitheDeliveries')->orderBy('id')->lockForUpdate()->get();
            $this->require($entries->count() === count($ids), 'Uma entrega selecionada está indisponível ou já foi vinculada.');
            $this->require($entries->isNotEmpty() || bccomp($calculation->remaining(), '0', 2) === 0, 'Selecione uma entrega para confirmar.');

            $confirmed = [];
            foreach ($entries as $entry) {
                if (bccomp($calculation->remaining(), '0', 2) === 0) {
                    break;
                }
                $this->allocate($context, $calculation, $entry);
                $confirmed[] = $entry->id;
            }
            $this->audit($context, $calculation, 'CONFIRMED', $requestId, ['transactions' => $confirmed, 'released_transactions' => $released]);

            return $this->completeIfPaid($context, $calculation);
        });
    }

    public function register(FinancialAccountContext $context, string $id, array $data, string $requestId): TitheCalculation
    {
        $id = strtolower($id);
        $requestId = strtolower($requestId);
        $data = validator($data, [
            'amount' => ['required', 'regex:/^\d{1,10}(?:\.\d{1,2})?$/', 'gt:0'],
            'date' => ['required', 'date_format:Y-m-d'],
            'category_id' => ['required', 'uuid'],
            'description' => ['nullable', 'string', 'max:255'],
        ])->validate();
        $data['amount'] = bcadd((string) $data['amount'], '0', 2);
        $data['category_id'] = strtolower($data['category_id']);
        $description = trim($data['description'] ?? '');
        $data['description'] = $description === '' ? null : $description;

        return $this->operate($context, 'REGISTERED', $requestId, strtolower($id), $data, function () use ($context, $id, $data, $requestId): TitheCalculation {
            $calculation = $this->calculation($context, $id, lock: true);
            $this->require($calculation->state === 'OPEN', 'O cálculo precisa estar aberto.');
            $released = $this->releaseInvalidAllocations($context, $calculation);
            $this->require(bccomp($calculation->remaining(), '0', 2) > 0, 'O cálculo precisa ter saldo.');
            $classes = $this->deliveryCategories($context);
            $this->require(isset($classes[$data['category_id']]), 'Escolha uma categoria de dízimo da sua conta.');
            $this->require($data['date'] >= $calculation->period_start->toDateString()
                && $data['date'] <= $this->today($context), 'Use a data real da entrega, a partir do início da competência e até hoje.');
            $entry = $this->transactions->create($context, [
                ...$data, 'type' => 'EXPENSE', 'status' => 'PAID', 'tithe_eligible' => false,
            ])->record;
            $this->allocate($context, $calculation, $entry);
            $this->audit($context, $calculation, 'REGISTERED', $requestId, ['transaction_id' => $entry->id, 'released_transactions' => $released]);

            return $this->completeIfPaid($context, $calculation);
        });
    }

    public function cancel(FinancialAccountContext $context, string $id, string $reason, string $requestId): TitheCalculation
    {
        $id = strtolower($id);
        $requestId = strtolower($requestId);
        $reason = trim($reason);

        return $this->operate($context, 'CANCELLED', $requestId, strtolower($id), ['reason' => $reason], function () use ($context, $id, $reason, $requestId): TitheCalculation {
            $calculation = $this->calculation($context, $id, lock: true);
            $this->require(in_array($calculation->state, ['OPEN', 'COMPLETED'], true), 'O cálculo não pode ser cancelado.');
            $this->require(trim($reason) !== '', 'Informe o motivo.');
            DB::table('tithe_calculation_items')->where('tithe_calculation_id', $id)->whereNull('released_at')->update(['released_at' => now()]);
            $calculation->activeAllocations()->update(['released_at' => now()]);
            $this->audit($context, $calculation, 'CANCELLED', $requestId, ['reason' => $reason, 'previous_state' => $calculation->state]);
            $calculation->forceFill(['state' => 'CANCELLED', 'completed_at' => null, 'completed_by' => null])->save();

            return $calculation;
        });
    }

    public function reopen(FinancialAccountContext $context, string $id, string $reason, string $requestId): TitheCalculation
    {
        $id = strtolower($id);
        $requestId = strtolower($requestId);
        $reason = trim($reason);

        return $this->operate($context, 'REOPENED', $requestId, strtolower($id), ['reason' => $reason], function () use ($context, $id, $reason, $requestId): TitheCalculation {
            $calculation = $this->calculation($context, $id, lock: true);
            $this->require($calculation->state === 'COMPLETED', 'Só é possível reabrir um cálculo concluído.');
            $this->require(trim($reason) !== '', 'Informe o motivo.');
            $released = $this->releaseInvalidAllocations($context, $calculation);
            $calculation->forceFill(['state' => 'OPEN', 'completed_at' => null, 'completed_by' => null])->save();
            $this->audit($context, $calculation, 'REOPENED', $requestId, ['reason' => $reason, 'released_transactions' => $released]);

            return $calculation;
        });
    }

    public function deliveryCategories(FinancialAccountContext $context): array
    {
        return array_filter($this->classification->effectiveFor($context), fn (array $entry) => $entry['modality'] === 'TITHE');
    }

    private function releaseInvalidAllocations(FinancialAccountContext $context, TitheCalculation $calculation): array
    {
        $active = $calculation->activeAllocations()->pluck('transaction_id')->all();
        if ($active === []) {
            return [];
        }

        $valid = $this->base->realized($context, $calculation->period_start)->where('type', 'EXPENSE')
            ->whereExists(fn ($query) => $query->selectRaw('1')->from('tithe_delivery_allocations')
                ->where('tithe_calculation_id', $calculation->id)->whereNull('released_at')
                ->whereColumn('transaction_id', 'transactions.id')->whereColumn('amount', '<=', 'transactions.amount'))
            ->whereKey($active)->orderBy('id')->lockForUpdate()->pluck('id')->all();
        $released = array_values(array_diff($active, $valid));
        if ($released !== []) {
            $calculation->activeAllocations()->whereIn('transaction_id', $released)->update(['released_at' => now()]);
        }

        return $released;
    }

    private function allocate(FinancialAccountContext $context, TitheCalculation $calculation, Transaction $entry): void
    {
        $remaining = $calculation->remaining();
        $amount = bccomp($entry->amount, $remaining, 2) > 0 ? $remaining : $entry->amount;
        $this->require(bccomp($amount, '0', 2) > 0, 'O valor selecionado ultrapassa as entregas necessárias.');
        DB::table('tithe_delivery_allocations')->insert([
            'id' => (string) Str::uuid(), 'tithe_calculation_id' => $calculation->id,
            'transaction_id' => $entry->id, 'confirmed_by' => $context->actor->id,
            'amount' => $amount, 'confirmed_at' => now(), 'released_at' => null,
            'confirmed_category_id' => $entry->category_id,
            'confirmed_classification_source_id' => $this->deliveryCategories($context)[$entry->category_id]['source'],
            'confirmed_modality' => 'TITHE',
        ]);
    }

    private function completeIfPaid(FinancialAccountContext $context, TitheCalculation $calculation): TitheCalculation
    {
        if (bccomp($calculation->remaining(), '0', 2) === 0) {
            $calculation->forceFill(['state' => 'COMPLETED', 'completed_at' => now(), 'completed_by' => $context->actor->id])->save();
            $this->audit($context, $calculation, 'COMPLETED', (string) Str::uuid());
        }

        return $calculation;
    }

    private function operate(FinancialAccountContext $context, string $action, string $requestId, ?string $id, array $intent, Closure $operation): TitheCalculation
    {
        $this->require(Str::isUuid($requestId), 'Identificador da operação inválido.');

        ksort($intent);
        $fingerprint = hash('sha256', json_encode([$context->account->id, $context->actor->id, $action, $id, $intent], JSON_THROW_ON_ERROR));

        $legacyFingerprint = hash('sha256', json_encode([$context->actor->id, $action, $id, $intent], JSON_THROW_ON_ERROR));

        return $context->write(function () use ($context, $requestId, $operation, $fingerprint, $legacyFingerprint): TitheCalculation {
            $previous = DB::table('tithe_calculation_events')->where('financial_account_id', $context->account->id)
                ->where('actor_id', $context->actor->id)->where('request_id', $requestId)->first();
            if ($previous) {
                $this->require(in_array($previous->intent_hash, [$fingerprint, $legacyFingerprint], true), 'Identificador já usado em outra operação.');

                return $this->calculation($context, $previous->tithe_calculation_id);
            }
            $settings = ContributionSettings::for($context->account->fresh());
            $this->require($settings['enabled'] && $settings['tithes'], 'O acompanhamento de dízimos precisa estar ativado.');

            $calculation = $operation();
            DB::table('tithe_calculation_events')->where('financial_account_id', $context->account->id)
                ->where('actor_id', $context->actor->id)->where('request_id', $requestId)
                ->update(['intent_hash' => $fingerprint]);

            return $calculation;
        }, attempts: 3);
    }

    private function calculation(FinancialAccountContext $context, string $id, bool $lock = false): TitheCalculation
    {
        $context->authorize();

        return $context->records(TitheCalculation::class)->whereNotNull('state')
            ->when($lock, fn (Builder $query) => $query->lockForUpdate())->findOrFail($id);
    }

    private function candidates(FinancialAccountContext $context, TitheCalculation $calculation): Builder
    {
        return $this->base->realized($context, $calculation->period_start)
            ->where('type', 'EXPENSE')->where('amount', '>', 0)->whereDoesntHave('activeTitheReservations')
            ->whereIn('category_id', array_keys($this->deliveryCategories($context)));
    }

    private function today(FinancialAccountContext $context): string
    {
        return Carbon::now($context->timezone())->toDateString();
    }

    private function audit(FinancialAccountContext $context, TitheCalculation $calculation, string $action, string $requestId, array $details = []): void
    {
        DB::table('tithe_calculation_events')->insert([
            'financial_account_id' => $context->account->id, 'tithe_calculation_id' => $calculation->id, 'actor_id' => $context->actor->id, 'request_id' => $requestId,
            'action' => $action, 'details' => json_encode($details, JSON_THROW_ON_ERROR), 'occurred_at' => now(),
        ]);
    }

    private function require(bool $condition, string $message): void
    {
        if (! $condition) {
            throw ValidationException::withMessages(['closing' => $message]);
        }
    }
}
