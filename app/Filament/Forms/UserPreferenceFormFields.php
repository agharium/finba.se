<?php

namespace App\Filament\Forms;

use App\Enums\Locale;
use App\Filament\Support\ActiveFinancialAccount;
use App\Services\LocationDefaultsService;
use App\Support\Geo\Support\GeoFields;
use Filament\Forms\Components\Component;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Toggle;
use Filament\Schemas\Components\Group;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Illuminate\Support\HtmlString;

class UserPreferenceFormFields
{
    /**
     * Profile / onboarding location fields backed by the Geo service.
     *
     * Form state uses geo_* identifiers. Only geo_city_id (external integer)
     * is persisted on users.geo_city_id.
     *
     * @return array<int, Component|\Filament\Schemas\Components\Component>
     */
    public static function locationFields(bool $requireRegion = false, bool $requireCity = false): array
    {
        return [
            self::localeSelect(),
            ...GeoFields::cascade(
                requireRegion: $requireRegion,
                requireCity: $requireCity,
            ),
        ];
    }

    public static function localeSelect(): Select
    {
        return Select::make('locale')
            ->label('Idioma')
            ->options(Locale::options())
            ->default(fn (): string => app(LocationDefaultsService::class)->inferLocale())
            ->native(false)
            ->live()
            ->afterStateUpdated(function (?string $state, Set $set): void {
                if (filled(auth()->user()?->geo_city_id)) {
                    return;
                }

                $set('geo_country_code', app(LocationDefaultsService::class)->countryFromLocale((string) $state));
                $set('geo_region_id', null);
                $set('geo_city_id', null);
            })
            ->required();
    }

    /**
     * @return array<int, Component|\Filament\Schemas\Components\Component>
     */
    public static function featureToggles(string $nestedGroupClass = 'finba-profile-advanced-nested'): array
    {
        return [
            self::advancedToggle(),
            self::nestedAccountsReceivableGroup($nestedGroupClass),
            self::contributionSettings(),
        ];
    }

    public static function advancedToggle(): Toggle
    {
        return Toggle::make('advanced')
            ->label('Modo avançado')
            ->helperText('Desbloqueia empréstimos, pessoas, subcategorias e outros recursos extras.')
            ->live()
            ->afterStateUpdated(function (bool $state, callable $set): void {
                if (! $state && ActiveFinancialAccount::canAdminister() && ActiveFinancialAccount::context()->account->personal_user_id !== null) {
                    $set('accounts_receivable', false);
                }
            });
    }

    public static function nestedAccountsReceivableGroup(string $groupClass = 'finba-profile-advanced-nested'): Group
    {
        return Group::make([
            Section::make('Recursos avançados adicionais')
                ->schema([
                    Toggle::make('accounts_receivable')
                        ->label('Recebo pagamentos depois')
                        ->helperText('Ative para controlar vendas a prazo, fiado e contas a receber.')
                        ->disabled(fn (): bool => ! ActiveFinancialAccount::canAdminister()),
                ])
                ->compact(),
        ])
            ->visible(fn (Get $get): bool => (bool) $get('advanced') || ActiveFinancialAccount::context()->account->personal_user_id === null || ActiveFinancialAccount::hasMultipleParticipants())
            ->extraAttributes([
                'class' => $groupClass,
            ]);
    }

    public static function contributionSettings(): Section
    {
        return Section::make('Contribuições religiosas')
            ->description('Acompanhe suas contribuições de acordo com suas práticas pessoais. Você pode alterar estas opções a qualquer momento.')
            ->statePath('contributions')
            ->disabled(fn (): bool => ! ActiveFinancialAccount::canAdminister())
            ->schema([
                Toggle::make('enabled')->label('Acompanhar contribuições religiosas')->default(false)->live(),
                Toggle::make('tithes')->label('Acompanhar dízimos')->live()
                    ->extraFieldWrapperAttributes(['class' => 'finba-contribution-modality'])
                    ->visible(fn (Get $get): bool => (bool) $get('enabled')),
                Toggle::make('firstfruits')->label('Acompanhar primícias')
                    ->visible(fn (Get $get): bool => $get('enabled') && $get('tithes'))
                    ->extraFieldWrapperAttributes(['class' => 'finba-contribution-detail'])
                    ->helperText('Equivalente a um dia de rendimento, calculado sobre a base mensal do dízimo.'),
                Toggle::make('offerings')->label('Acompanhar ofertas')->live()
                    ->extraFieldWrapperAttributes(['class' => 'finba-contribution-modality'])
                    ->visible(fn (Get $get): bool => (bool) $get('enabled')),
                Toggle::make('offering_goal')->label('Exibir meta voluntária de ofertas de 10%')
                    ->visible(fn (Get $get): bool => $get('enabled') && $get('offerings'))
                    ->extraFieldWrapperAttributes(['class' => 'finba-contribution-detail'])
                    ->helperText(new HtmlString(
                        'Algumas pessoas adotam voluntariamente 10% para dízimos e outros 10% para ofertas, inspiradas na referência ao quinto em <a href="https://www.bibliaonline.com.br/acf/gn/47/23-26" target="_blank" rel="noopener noreferrer">Gênesis 47:23–26</a>. Trata-se de uma escolha pessoal, sem obrigação estabelecida pela passagem.'
                    )),
            ]);
    }
}
