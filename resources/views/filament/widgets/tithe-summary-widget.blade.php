@php
    use App\Support\DashboardMetrics;
@endphp

<div class="finba-dashboard-section finba-dashboard-tithe">
    <h2 class="finba-dashboard-section__title">Contribuições religiosas</h2>
    <div class="finba-dashboard-tithe__card">
        @if ($summary['unreconciled'] > 0)
            <p>{{ $summary['unreconciled'] }} movimentação(ões) com elegibilidade legada ainda não revisada nesta competência.</p>
        @endif
        <dl class="finba-dashboard-tithe__rows">
            @if ($settings['tithes'])
                <div><dt>Dízimo calculado</dt><dd>{{ DashboardMetrics::formatMoney($summary['tithe_due']) }}</dd></div>
                <div><dt>Dízimo entregue</dt><dd>{{ DashboardMetrics::formatMoney($summary['delivered']['TITHE']) }}</dd></div>
                <div><dt>Base histórica</dt><dd>{{ DashboardMetrics::formatMoney($summary['base']) }}</dd></div>
                <div><dt>Base disponível</dt><dd>{{ DashboardMetrics::formatMoney($summary['available_base']) }}</dd></div>
                <div><dt>Base reservada</dt><dd>{{ DashboardMetrics::formatMoney($summary['reserved_base']) }}</dd></div>
                <div><dt>Dízimo da base disponível</dt><dd>{{ DashboardMetrics::formatMoney($summary['tithe_pending']) }}</dd></div>
                <div><dt>Saldo de cálculos abertos</dt><dd>{{ DashboardMetrics::formatMoney($summary['open_tithe_balance']) }}</dd></div>
            @endif
            @if ($settings['offerings'])
                <div><dt>Total ofertado</dt><dd>{{ DashboardMetrics::formatMoney($summary['delivered']['OFFERING']) }}</dd></div>
                @if ($summary['offering_goal'] !== null)
                    <div><dt>Meta voluntária</dt><dd>{{ DashboardMetrics::formatMoney($summary['offering_goal']) }}</dd></div>
                    @if ($summary['offering_progress'] !== null)
                        <div><dt>Progresso da meta</dt><dd>{{ $summary['offering_progress'] }}%</dd></div>
                    @endif
                @endif
            @endif
            @if ($settings['firstfruits'])
                <div><dt>Primícias de referência</dt><dd>{{ DashboardMetrics::formatMoney($summary['firstfruits']) }}</dd></div>
                <div><dt>Primícias entregues</dt><dd>{{ DashboardMetrics::formatMoney($summary['delivered']['FIRSTFRUITS']) }}</dd></div>
            @endif
        </dl>
        @if ($settings['tithes'])
            @if (bccomp($summary['tithe_pending'], '0', 2) > 0)
                {{ $this->openCalculationAction }}
            @endif
            @foreach ($calculations as $calculation)
                <div wire:key="tithe-calculation-{{ $calculation->id }}" class="finba-dashboard-tithe__row">
                    <span>{{ match ($calculation->state) { 'OPEN' => 'Aberto', 'COMPLETED' => 'Concluído', default => 'Cancelado' } }}
                        · {{ DashboardMetrics::formatMoney($calculation->tithe_amount) }}</span>
                    @if ($calculation->state === 'OPEN')
                        <span>Saldo {{ DashboardMetrics::formatMoney($calculation->remaining()) }}</span>
                        {{ ($this->confirmDeliveriesAction)(['id' => $calculation->id]) }}
                        {{ ($this->registerDeliveryAction)(['id' => $calculation->id]) }}
                    @elseif ($calculation->state === 'COMPLETED')
                        {{ ($this->reopenCalculationAction)(['id' => $calculation->id]) }}
                    @endif
                    @if ($calculation->state !== 'CANCELLED')
                        {{ ($this->cancelCalculationAction)(['id' => $calculation->id]) }}
                    @endif
                </div>
            @endforeach
        @endif
        <x-filament-actions::modals />
    </div>
</div>
