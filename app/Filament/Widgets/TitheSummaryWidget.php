<?php

namespace App\Filament\Widgets;

use App\Filament\Support\ActiveFinancialAccount;
use App\Filament\Support\LastFinancialUpdate;
use App\Filament\Widgets\Concerns\InteractsWithDashboardPeriod;
use App\Models\Category;
use App\Models\TitheCalculation;
use App\Services\ContributionMetrics;
use App\Services\ContributionSettings;
use App\Services\TitheClosingService;
use Filament\Actions\Action;
use Filament\Actions\Concerns\InteractsWithActions;
use Filament\Actions\Contracts\HasActions;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Hidden;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Schemas\Concerns\InteractsWithSchemas;
use Filament\Schemas\Contracts\HasSchemas;
use Filament\Widgets\Widget;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class TitheSummaryWidget extends Widget implements HasActions, HasSchemas
{
    use InteractsWithActions;
    use InteractsWithDashboardPeriod;
    use InteractsWithSchemas;

    protected static bool $isDiscovered = false;

    protected static ?int $sort = 2;

    protected int|string|array $columnSpan = 'full';

    protected string $view = 'filament.widgets.tithe-summary-widget';

    public static function canView(): bool
    {
        $user = auth()->user();
        $settings = $user ? ContributionSettings::for(ActiveFinancialAccount::context()->account) : [];

        return ($settings['enabled'] ?? false) && ($settings['tithes'] || $settings['offerings'] || $settings['firstfruits']);
    }

    public function openCalculationAction(): Action
    {
        return $this->closingAction('openCalculation', 'Abrir cálculo', [],
            fn (TitheClosingService $service, array $data) => $service->open(ActiveFinancialAccount::context(), $this->dashboardPeriod(), $data['request_id']));
    }

    public function confirmDeliveriesAction(): Action
    {
        return $this->closingAction('confirmDeliveries', 'Confirmar entregas existentes', fn (array $arguments): array => [
            Select::make('deliveries')->label('Despesas de dízimo sugeridas')->multiple()->searchable()
                ->options(fn () => isset($arguments['id']) ? app(TitheClosingService::class)->suggestions(ActiveFinancialAccount::context(), $arguments['id']) : []),
        ], fn (TitheClosingService $service, array $data, array $arguments) => $service->confirm(
            ActiveFinancialAccount::context(), $arguments['id'], $data['deliveries'] ?? [], $data['request_id']));
    }

    public function registerDeliveryAction(): Action
    {
        return $this->closingAction('registerDelivery', 'Registrar nova entrega', [
            TextInput::make('amount')->label('Valor da entrega')->numeric()->minValue(0.01)->required(),
            DatePicker::make('date')->label('Data efetiva')->required(),
            Select::make('category_id')->label('Categoria de dízimo')->required()->searchable()->options(
                fn () => Category::query()->where('financial_account_id', ActiveFinancialAccount::context()->account->id)->whereNull('archived_at')
                    ->whereKey(array_keys(app(TitheClosingService::class)->deliveryCategories(ActiveFinancialAccount::context())))
                    ->orderBy('name')->pluck('name', 'id')->all(),
            ),
            TextInput::make('description')->label('Descrição')->maxLength(255),
        ], fn (TitheClosingService $service, array $data, array $arguments) => $service->register(
            ActiveFinancialAccount::context(), $arguments['id'], $data, $data['request_id']))
            ->modalDescription('Cria uma despesa real. Para uma despesa já lançada, confirme uma entrega existente.');
    }

    public function cancelCalculationAction(): Action
    {
        return $this->closingAction('cancelCalculation', 'Cancelar cálculo', [TextInput::make('reason')->label('Motivo')->required()->maxLength(255)],
            fn (TitheClosingService $service, array $data, array $arguments) => $service->cancel(
                ActiveFinancialAccount::context(), $arguments['id'], $data['reason'], $data['request_id']))->color('danger');
    }

    public function reopenCalculationAction(): Action
    {
        return $this->closingAction('reopenCalculation', 'Reabrir cálculo', [TextInput::make('reason')->label('Motivo')->required()->maxLength(255)],
            fn (TitheClosingService $service, array $data, array $arguments) => $service->reopen(
                ActiveFinancialAccount::context(), $arguments['id'], $data['reason'], $data['request_id']));
    }

    private function closingAction(string $name, string $label, array|\Closure $fields, \Closure $operation): Action
    {
        $action = Action::make($name)->label($label)->link()
            ->authorize(fn (): bool => self::canView() && ContributionSettings::for(ActiveFinancialAccount::context()->account)['tithes'])
            ->schema(fn (array $arguments): array => [
                Hidden::make('request_id')->default(fn () => (string) Str::uuid()),
                ...(is_array($fields) ? $fields : $fields($arguments)),
            ])
            ->action(function (Action $action, TitheClosingService $service, array $data, array $arguments) use ($operation): void {
                try {
                    $operation($service, $data, $arguments);
                } catch (ValidationException $exception) {
                    Notification::make()->title($exception->getMessage())->danger()->send();
                    $action->halt();
                }
                Notification::make()->title('Cálculo atualizado')->success()->send();
            });

        if ($name !== 'openCalculation') {
            $action->record(fn (array $arguments): ?TitheCalculation => Str::isUuid($arguments['id'] ?? '')
                ? ActiveFinancialAccount::context()->records(TitheCalculation::class)->find($arguments['id'])
                : null);
            LastFinancialUpdate::apply($action);
        }

        return $action;
    }

    protected function getViewData(): array
    {
        $user = auth()->user();

        $summary = app(ContributionMetrics::class)->forMonth(ActiveFinancialAccount::context(), $this->dashboardPeriod());

        return [
            'settings' => ContributionSettings::for(ActiveFinancialAccount::context()->account),
            'calculations' => $summary['calculations'],
            'summary' => $summary,
        ];
    }
}
