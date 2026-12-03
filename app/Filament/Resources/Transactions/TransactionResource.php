<?php

namespace App\Filament\Resources\Transactions;

use App\Enums\IncomePaymentMode;
use App\Enums\LoanStatus;
use App\Enums\LoanType;
use App\Enums\Purpose;
use App\Enums\TransactionEntryMode;
use App\Enums\TransactionType;
use App\Filament\Components\MoneyInput;
use App\Filament\Forms\TitheEligibilityFields;
use App\Filament\Resources\People\PersonResource;
use App\Filament\Resources\Transactions\Pages\ManageTransactions;
use App\Filament\Support\ActiveFinancialAccount;
use App\Filament\Support\LastFinancialUpdate;
use App\Filament\Support\SessionResource;
use App\Models\Category;
use App\Models\Loan;
use App\Models\Person;
use App\Models\Transaction;
use App\Services\ContributionSettings;
use App\Services\TitheEligibility;
use App\Services\TransactionService;
use App\Support\Geo\Support\GeoCityResolver;
use App\Support\Geo\Support\GeoFields;
use App\Support\Geo\Support\GeoPresenter;
use App\Support\Helpers;
use App\Support\InstallmentDistributor;
use App\Support\MoneyFormatter;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Actions\BulkActionGroup;
use Filament\Actions\DeleteAction;
use Filament\Actions\DeleteBulkAction;
use Filament\Actions\EditAction;
use Filament\Actions\ViewAction;
use Filament\Forms\Components\CheckboxList;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Hidden;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Forms\Components\ToggleButtons;
use Filament\Infolists\Components\TextEntry;
use Filament\Notifications\Notification;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Filament\Support\Enums\FontWeight;
use Filament\Support\Enums\TextSize;
use Filament\Support\Exceptions\Halt;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Columns\ViewColumn;
use Filament\Tables\Enums\FiltersLayout;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Filters\TernaryFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Arr;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class TransactionResource extends SessionResource
{
    protected static bool $isScopedToTenant = false;

    protected static ?string $model = Transaction::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedWallet;

    protected static ?string $navigationLabel = 'Transações';

    protected static ?string $modelLabel = 'Transação';

    protected static ?string $pluralModelLabel = 'Transações';

    protected static ?string $recordTitleAttribute = 'description';

    protected static ?int $navigationSort = 10;

    public static function getEloquentQuery(): Builder
    {
        return parent::getEloquentQuery()
            ->with(['category.parent', 'person', 'loan', 'installmentGroup'])
            ->where('financial_account_id', ActiveFinancialAccount::context()->account->id);
    }

    public static function form(Schema $schema): Schema
    {
        $user = Auth::user();

        return $schema
            ->components([
                ToggleButtons::make('type')
                    ->label('Tipo')
                    ->options(TransactionType::options())
                    ->icons(TransactionType::icons())
                    ->colors(TransactionType::colors())
                    ->inline()
                    ->grouped()
                    ->required()
                    ->live()
                    ->afterStateUpdated(function (callable $get, callable $set, ?string $state): void {
                        self::applyTitheDefault($get('category_id'), $state, $set);
                        $parentId = $get('parent_category_id');

                        if (! $parentId || ! $state) {
                            return;
                        }

                        $parent = Category::query()
                            ->where('financial_account_id', ActiveFinancialAccount::context()->account->id)
                            ->find($parentId);

                        if (! $parent || ! in_array($state, $parent->types ?? [])) {
                            $set('parent_category_id', null);
                            $set('child_category_id', null);
                            $set('category_id', null);
                            $set('person_id', null); // opcional, se pessoa também depende do type
                            $set('tithe_eligible', false);
                        }
                    }),

                ToggleButtons::make('payment_mode')
                    ->label('Forma de recebimento')
                    ->options(IncomePaymentMode::options())
                    ->default(IncomePaymentMode::NOW->value)
                    ->inline()
                    ->grouped()
                    ->live()
                    ->visible(fn (callable $get, string $operation): bool => $operation === 'create'
                        && self::userUsesAccountsReceivable()
                        && $get('type') === TransactionType::INCOME->value
                        && ($get('entry_mode') ?? TransactionEntryMode::IMMEDIATE->value) !== TransactionEntryMode::INSTALLMENT->value)
                    ->dehydrated(),

                ToggleButtons::make('entry_mode')
                    ->label('Forma de lançamento')
                    ->options(TransactionEntryMode::options())
                    ->default(TransactionEntryMode::IMMEDIATE->value)
                    ->inline()
                    ->grouped()
                    ->live()
                    ->dehydrated()
                    ->visible(fn (callable $get, string $operation): bool => $operation === 'create'
                        && filled($get('type'))
                        && ! self::isReceivableLaterForm($get)
                        && ! self::isReceivablePaymentForm($get))
                    ->afterStateUpdated(function (callable $set, ?string $state): void {
                        if ($state === TransactionEntryMode::INSTALLMENT->value) {
                            $set('payment_mode', IncomePaymentMode::NOW->value);
                            $set('has_loan', false);
                            $set('loan_id', null);
                        }
                    }),

                MoneyInput::make('amount')
                    ->label(fn (callable $get, string $operation): string => $operation === 'create'
                        && ($get('entry_mode') ?? TransactionEntryMode::IMMEDIATE->value) === TransactionEntryMode::INSTALLMENT->value
                        ? 'Valor total'
                        : 'Valor')
                    ->required()
                    ->minValue(0.01)
                    ->disabled(fn (?Transaction $record): bool => filled($record?->installment_group_id))
                    ->dehydrated(),

                TextInput::make('description')
                    ->label('Descrição'),

                TextInput::make('installments_count')
                    ->label('Número de parcelas')
                    ->numeric()
                    ->integer()
                    ->minValue(InstallmentDistributor::MIN_INSTALLMENTS)
                    ->maxValue(InstallmentDistributor::MAX_INSTALLMENTS)
                    ->required(fn (callable $get): bool => ($get('entry_mode') ?? TransactionEntryMode::IMMEDIATE->value) === TransactionEntryMode::INSTALLMENT->value)
                    ->visible(fn (callable $get, string $operation): bool => $operation === 'create'
                        && ($get('entry_mode') ?? TransactionEntryMode::IMMEDIATE->value) === TransactionEntryMode::INSTALLMENT->value)
                    ->dehydrated(fn (callable $get, string $operation): bool => $operation === 'create'
                        && ($get('entry_mode') ?? TransactionEntryMode::IMMEDIATE->value) === TransactionEntryMode::INSTALLMENT->value),

                DatePicker::make('date')
                    ->label(fn (callable $get, string $operation): string => $operation === 'create'
                        && ($get('entry_mode') ?? TransactionEntryMode::IMMEDIATE->value) === TransactionEntryMode::INSTALLMENT->value
                        ? 'Data da primeira parcela'
                        : 'Data')
                    ->required()
                    ->default(now())
                    ->disabled(fn (?Transaction $record): bool => filled($record?->installment_group_id))
                    ->dehydrated(),
                PersonResource::withQuickCreate(
                    Select::make('person_id')
                        ->label('Pessoa')
                        ->options(fn (callable $get): array => Person::query()
                            ->where('financial_account_id', ActiveFinancialAccount::context()->account->id)
                            ->when(
                                $get('type'),
                                fn (Builder $query, string $type) => $query->whereJsonContains('types', $type),
                            )
                            ->orderBy('name')
                            ->pluck('name', 'id')
                            ->all())
                        ->searchable()
                        ->preload()
                        ->nullable()
                        ->live()
                        ->required(fn (callable $get): bool => self::isReceivableLaterForm($get))
                        ->visible(fn (): bool => ActiveFinancialAccount::hasAdvancedFeatures())
                        ->disabled(fn (callable $get): bool => blank($get('type')))
                        ->helperText(fn (callable $get): ?string => blank($get('type'))
                            ? 'Selecione o tipo para carregar as pessoas compatíveis.'
                            : null)
                        ->afterStateUpdated(function (?string $state, callable $set): void {
                            if (! $state) {
                                return;
                            }

                            $person = Person::query()
                                ->where('financial_account_id', ActiveFinancialAccount::context()->account->id)
                                ->whereKey($state)
                                ->first();

                            if (! $person?->geo_city_id) {
                                return;
                            }

                            $location = app(GeoCityResolver::class)->formStateFromCityId($person->geo_city_id);
                            $set('geo_country_code', $location['geo_country_code']);
                            $set('geo_region_id', $location['geo_region_id']);
                            $set('geo_city_id', $location['geo_city_id']);
                        }),
                    fn (Select $component): array => Arr::wrap(($component->getGetCallback())('type')),
                ),

                ...GeoFields::cascade(
                    visible: fn (): bool => ActiveFinancialAccount::hasAdvancedFeatures(),
                ),

                Select::make('parent_category_id')
                    ->label('Categoria')
                    ->options(fn (callable $get, ?Transaction $record): array => Category::query()
                        ->where(fn (Builder $query) => $query->whereNull('archived_at')
                            ->orWhereKey($record?->category?->parent_id ?? $record?->category_id))
                        ->where('financial_account_id', ActiveFinancialAccount::context()->account->id)
                        ->whereNull('parent_id')
                        ->when(
                            $get('type'),
                            fn (Builder $query, string $type) => $query->whereJsonContains('types', $type),
                        )
                        ->orderBy('name')
                        ->pluck('name', 'id')
                        ->all())
                    ->searchable()
                    ->preload()
                    ->nullable()
                    ->live()
                    ->dehydrated(false)
                    ->disabled(fn (callable $get): bool => blank($get('type')))
                    ->afterStateUpdated(function (callable $set, ?string $state, callable $get): void {
                        $set('child_category_id', null);
                        $set('category_id', $state);

                        self::applyTitheDefault($state, $get('type'), $set);
                    })
                    ->hintAction(
                        Action::make('createCategory')
                            ->label('Adicionar categoria')
                            ->icon('heroicon-m-plus')
                            ->visible(fn (callable $get): bool => filled($get('type')))
                            ->form(fn (callable $get): array => [
                                TextInput::make('name')
                                    ->label('Nome')
                                    ->required()
                                    ->maxLength(255)
                                    ->rule(fn (callable $get) => Rule::unique('categories', 'name')
                                        ->where('financial_account_id', ActiveFinancialAccount::context()->account->id)
                                        ->where(fn ($query) => $get('parent_id')
                                            ? $query->where('parent_id', $get('parent_id'))
                                            : $query->whereNull('parent_id')))
                                    ->validationMessages([
                                        'unique' => 'Você já possui uma categoria com este nome neste nível.',
                                    ]),

                                Select::make('parent_id')
                                    ->label('Categoria pai')
                                    ->options(fn (): array => Category::query()
                                        ->where('financial_account_id', ActiveFinancialAccount::context()->account->id)
                                        ->whereNull('parent_id')
                                        ->whereNull('archived_at')
                                        ->whereJsonContains('types', $get('type'))
                                        ->orderBy('name')
                                        ->pluck('name', 'id')
                                        ->all())
                                    ->native(false)
                                    ->searchable()
                                    ->preload()
                                    ->nullable()
                                    ->helperText('Se selecionar uma categoria pai, a nova categoria será criada como subcategoria.'),

                                CheckboxList::make('types')
                                    ->label('Tipo')
                                    ->options(TransactionType::options())
                                    ->default(fn () => [$get('type')])
                                    ->columns(2)
                                    ->required()
                                    ->minItems(1)
                                    ->live(),

                                ...TitheEligibilityFields::category(),
                            ])
                            ->action(function (array $data, callable $set, callable $get): void {
                                $category = ActiveFinancialAccount::context()->createRecord(Category::class, [
                                    'name' => $data['name'],
                                    'types' => $data['types'],
                                    'tithe_income_default' => $data['tithe_income_default'] ?? false,
                                    'tithe_expense_default' => $data['tithe_expense_default'] ?? false,
                                    'parent_id' => $data['parent_id'] ?? null,
                                ]);

                                if (count($data['types']) === 1) {
                                    $set('type', $data['types'][0]);
                                }

                                self::applyTitheDefault($category->id, $get('type'), $set);

                                if ($category->parent_id) {
                                    $set('parent_category_id', $category->parent_id);
                                    $set('child_category_id', $category->id);
                                    $set('category_id', $category->id);
                                } else {
                                    $set('parent_category_id', $category->id);
                                    $set('child_category_id', null);
                                    $set('category_id', $category->id);
                                }
                            })
                    ),

                Select::make('child_category_id')
                    ->label('Subcategoria')
                    ->options(fn (callable $get, ?Transaction $record): array => Category::query()
                        ->where(fn (Builder $query) => $query->whereNull('archived_at')->orWhereKey($record?->category_id))
                        ->where('financial_account_id', ActiveFinancialAccount::context()->account->id)
                        ->where('parent_id', $get('parent_category_id'))
                        ->orderBy('name')
                        ->pluck('name', 'id')
                        ->all())
                    ->searchable()
                    ->preload()
                    ->nullable()
                    ->live()
                    ->dehydrated(false)
                    ->visible(fn (callable $get): bool => filled($get('parent_category_id'))
                        && Category::query()
                            ->where('financial_account_id', ActiveFinancialAccount::context()->account->id)
                            ->where('parent_id', $get('parent_category_id'))
                            ->exists()
                    )
                    ->afterStateUpdated(function (callable $get, callable $set, ?string $state): void {
                        $categoryId = $state ?: $get('parent_category_id');

                        $set('category_id', $categoryId);

                        if (! $state) {
                            self::applyTitheDefault($categoryId, $get('type'), $set);

                            return;
                        }

                        $category = Category::query()
                            ->where('financial_account_id', ActiveFinancialAccount::context()->account->id)
                            ->find($state);

                        $types = $category?->types ?? [];

                        if (count($types) === 1) {
                            $set('type', $types[0]);
                        }

                        self::applyTitheDefault($state, $get('type'), $set);
                    }),

                Toggle::make('has_loan')
                    ->columnSpanFull(fn (callable $get): bool => ! filled($get('parent_category_id')))
                    ->label(fn (callable $get): string => match ($get('type')) {
                        TransactionType::INCOME->value => self::userUsesAccountsReceivable()
                            ? 'Relacionar com dívida ou conta a receber'
                            : 'Relacionar com dívida',
                        TransactionType::EXPENSE->value => 'Relacionar com empréstimo',
                        default => 'Relacionar',
                    })
                    ->live()
                    ->dehydrated(false)
                    ->visible(fn (callable $get): bool => ActiveFinancialAccount::hasAdvancedFeatures()
                        && filled($get('type'))
                        && ! self::isReceivableLaterForm($get)
                        && ! self::isInstallmentForm($get)
                    ),

                Select::make('loan_link_kind')
                    ->label('Tipo de vínculo')
                    ->options([
                        LoanType::BORROWED->value => 'Dívida',
                        LoanType::RECEIVABLE->value => 'Conta a receber',
                    ])
                    ->default(LoanType::BORROWED->value)
                    ->live()
                    ->dehydrated(false)
                    ->visible(fn (callable $get): bool => self::userUsesAccountsReceivable()
                        && $get('type') === TransactionType::INCOME->value
                        && (bool) $get('has_loan')
                        && ! self::isReceivableLaterForm($get)
                    ),

                Select::make('loan_id')
                    ->label(fn (callable $get): string => match ($get('type')) {
                        TransactionType::INCOME->value => $get('loan_link_kind') === LoanType::RECEIVABLE->value
                            ? 'Conta a receber'
                            : 'Dívida',
                        TransactionType::EXPENSE->value => 'Empréstimo concedido',
                        default => 'Vínculo',
                    })
                    ->options(function (callable $get): array {
                        $loanType = self::resolveLoanTypeForTransactionForm($get);

                        if (! $loanType) {
                            return [];
                        }

                        return Loan::query()
                            ->where('financial_account_id', ActiveFinancialAccount::context()->account->id)
                            ->where('status', LoanStatus::OPEN->value)
                            ->where('type', $loanType->value)
                            ->orderBy('description')
                            ->pluck('description', 'id')
                            ->all();
                    })
                    ->searchable()
                    ->preload()
                    ->nullable()
                    ->visible(fn (callable $get): bool => ActiveFinancialAccount::hasAdvancedFeatures()
                        && filled($get('type'))
                        && (bool) $get('has_loan')
                        && ! self::isReceivableLaterForm($get)
                    ),

                TitheEligibilityFields::transaction(),

                Hidden::make('tithe_eligibility_changed')->default(false)->dehydrated(false),

                Hidden::make('category_id')
                    ->dehydrated(),
            ]);
    }

    public static function infolist(Schema $schema): Schema
    {
        return $schema
            ->defaultCurrency(fn (): string => MoneyFormatter::currencyCode())
            ->defaultNumberLocale(fn (): string => MoneyFormatter::numberLocale())
            ->components([
                Section::make()
                    ->schema([
                        Grid::make([
                            'default' => 1,
                            'sm' => 4,
                        ])
                            ->schema([
                                Grid::make(1)
                                    ->schema([
                                        TextEntry::make('description')
                                            ->label('Descrição')
                                            ->hiddenLabel()
                                            ->state(fn (Transaction $record): string => filled($record->description)
                                                ? $record->description
                                                : 'Sem descrição')
                                            ->size(TextSize::Large)
                                            ->weight(FontWeight::Bold)
                                            ->extraAttributes(fn (Transaction $record): array => [
                                                'class' => filled($record->description)
                                                    ? 'finba-transaction-view__title'
                                                    : 'finba-transaction-view__title finba-transaction-view__title--empty',
                                            ]),

                                        TextEntry::make('amount')
                                            ->label('Valor')
                                            ->hiddenLabel()
                                            ->money()
                                            ->size(TextSize::Large)
                                            ->weight(FontWeight::ExtraBold)
                                            ->extraAttributes([
                                                'class' => 'finba-transaction-view__amount',
                                            ]),
                                    ])
                                    ->columnSpan([
                                        'default' => 1,
                                        'sm' => 3,
                                    ]),

                                Grid::make(1)
                                    ->schema([
                                        TextEntry::make('type')
                                            ->label('Tipo')
                                            ->hiddenLabel()
                                            ->badge()
                                            ->formatStateUsing(fn (TransactionType|string|null $state): string => self::formatType($state))
                                            ->color(fn (TransactionType|string|null $state): string => self::typeColor($state))
                                            ->extraAttributes([
                                                'class' => 'finba-transaction-view__type',
                                            ]),

                                        TextEntry::make('date')
                                            ->label('Data')
                                            ->hiddenLabel()
                                            ->date('d/m/Y')
                                            ->extraAttributes([
                                                'class' => 'finba-transaction-view__muted',
                                            ]),
                                    ])
                                    ->extraAttributes([
                                        'class' => 'finba-transaction-view__meta',
                                    ]),
                            ]),
                    ])
                    ->extraAttributes([
                        'class' => 'finba-transaction-view finba-transaction-view__hero',
                    ])
                    ->columnSpanFull(),

                Section::make('Detalhes')
                    ->schema([
                        Grid::make([
                            'default' => 1,
                            'md' => 2,
                        ])
                            ->schema([
                                TextEntry::make('category_path')
                                    ->label('Categoria')
                                    ->state(fn (Transaction $record): ?string => self::formatCategoryPath($record))
                                    ->visible(fn (Transaction $record): bool => filled(self::formatCategoryPath($record)))
                                    ->extraAttributes([
                                        'class' => 'finba-transaction-view__detail',
                                    ]),

                                TextEntry::make('subcategory_name')
                                    ->label('Subcategoria')
                                    ->state(fn (Transaction $record): ?string => $record->category?->parent ? $record->category->name : null)
                                    ->visible(fn (Transaction $record): bool => filled($record->category?->parent))
                                    ->extraAttributes([
                                        'class' => 'finba-transaction-view__detail',
                                    ]),

                                TextEntry::make('person.name')
                                    ->label('Pessoa')
                                    ->visible(fn (Transaction $record): bool => filled($record->person?->name))
                                    ->extraAttributes([
                                        'class' => 'finba-transaction-view__detail',
                                    ]),

                                TextEntry::make('city_display')
                                    ->label('Cidade')
                                    ->state(fn (Transaction $record): ?string => self::formatCityDisplay($record))
                                    ->visible(fn (Transaction $record): bool => filled(self::formatCityDisplay($record)))
                                    ->extraAttributes([
                                        'class' => 'finba-transaction-view__detail',
                                    ]),

                                TextEntry::make('installment_label')
                                    ->label('Parcela')
                                    ->state(fn (Transaction $record): ?string => self::installmentLabel($record))
                                    ->visible(fn (Transaction $record): bool => filled(self::installmentLabel($record)))
                                    ->badge()
                                    ->color('info')
                                    ->extraAttributes([
                                        'class' => 'finba-transaction-view__detail',
                                    ]),
                            ]),
                    ])
                    ->visible(fn (Transaction $record): bool => filled($record->person?->name)
                        || filled(self::formatCategoryPath($record))
                        || filled(self::formatCityDisplay($record))
                        || filled($record->category?->parent)
                        || filled(self::installmentLabel($record)))
                    ->extraAttributes([
                        'class' => 'finba-transaction-view finba-transaction-view__details',
                    ])
                    ->columnSpanFull(),
            ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->defaultCurrency(fn (): string => MoneyFormatter::currencyCode())
            ->defaultNumberLocale(fn (): string => MoneyFormatter::numberLocale())
            ->recordTitleAttribute('description')
            ->defaultSort('date', 'desc')
            ->columns([
                ViewColumn::make('mobile_card')
                    ->label('')
                    ->view('filament.resources.transactions.mobile-card')
                    ->extraCellAttributes([
                        'class' => 'finba-mobile-card-cell',
                    ]),

                // TextColumn::make('date')
                //     ->label('Data')
                //     ->date()
                //     ->sortable()
                //     ->visibleFrom('md'),

                TextColumn::make('description')
                    ->label('Descrição')
                    ->placeholder('-')
                    ->searchable(query: fn (Builder $query, string $search): Builder => Helpers::whereUnaccentedLike(
                        $query,
                        'transactions.description',
                        $search,
                    ))
                    ->formatStateUsing(function (?string $state, Transaction $record): string {
                        $label = self::installmentLabel($record);
                        $description = filled($state) ? $state : '-';

                        return filled($label)
                            ? "{$description} · {$label}"
                            : $description;
                    })
                    ->limit(48)
                    ->visibleFrom('md'),

                // TextColumn::make('type')
                //     ->label('Tipo')
                //     ->badge()
                //     ->formatStateUsing(fn (?string $state): string => self::formatType($state))
                //     ->color(fn (?string $state): string => self::typeColor($state))
                //     ->sortable(),

                // TextColumn::make('status')
                //     ->label('Status')
                //     ->badge()
                //     ->formatStateUsing(fn (?string $state): string => self::formatStatus($state))
                //     ->color(fn (?string $state): string => self::statusColor($state))
                //     ->sortable(),

                // TextColumn::make('amount')
                //     ->label('Valor')
                //     ->money()
                //     ->sortable()
                //     ->visibleFrom('md'),

                TextColumn::make('category.name')
                    ->label('Categoria')
                    ->placeholder('-')
                    ->searchable(query: fn (Builder $query, string $search): Builder => $query->whereHas(
                        'category',
                        fn (Builder $query): Builder => $query
                            ->where(fn (Builder $query): Builder => Helpers::whereUnaccentedLike($query, 'name', $search))
                            ->orWhereHas(
                                'parent',
                                fn (Builder $query): Builder => Helpers::whereUnaccentedLike($query, 'name', $search),
                            ),
                    ))
                    ->visibleFrom('md'),

                TextColumn::make('geo_city_id')
                    ->label('Cidade')
                    ->placeholder('-')
                    ->formatStateUsing(fn (?int $state): ?string => app(GeoPresenter::class)->cityLabel($state))
                    ->visibleFrom('md'),

                TextColumn::make('person.name')
                    ->label('Pessoa')
                    ->placeholder('-')
                    ->searchable(query: fn (Builder $query, string $search): Builder => $query->whereHas(
                        'person',
                        fn (Builder $query): Builder => Helpers::whereUnaccentedLike($query, 'name', $search),
                    ))
                    ->visibleFrom('md'),

                // TextColumn::make('loan.description')
                //     ->label('Empréstimo / dívida')
                //     ->placeholder('-')
                //     ->toggleable(isToggledHiddenByDefault: true)
                //     ->visibleFrom('md'),

                // TextColumn::make('installment_number')
                //     ->label('Parcela')
                //     ->placeholder('-')
                //     ->toggleable(isToggledHiddenByDefault: true)
                //     ->visibleFrom('md'),

                // TextColumn::make('created_at')
                //     ->label('Criado em')
                //     ->dateTime()
                //     ->sortable()
                //     ->toggleable(isToggledHiddenByDefault: true),

                // TextColumn::make('updated_at')
                //     ->label('Atualizado em')
                //     ->dateTime()
                //     ->sortable()
                //     ->toggleable(isToggledHiddenByDefault: true)
                //     ->visibleFrom('md'),
            ])
            ->filters([
                SelectFilter::make('year')
                    ->label('Ano')
                    ->placeholder('Todos os anos')
                    ->options(fn (): array => self::availableYearOptions())
                    ->native(false)
                    ->query(function (Builder $query, array $data): void {
                        if (blank($data['value'] ?? null)) {
                            return;
                        }

                        $query->whereYear('date', (int) $data['value']);
                    }),

                SelectFilter::make('month')
                    ->label('Mês')
                    ->placeholder('Todos os meses')
                    ->options(fn (mixed $livewire = null): array => self::availableMonthOptions(
                        Helpers::filamentFilterValue($livewire, 'year')
                    ))
                    ->native(false)
                    ->query(function (Builder $query, array $data): void {
                        if (blank($data['value'] ?? null)) {
                            return;
                        }

                        $query->whereMonth('date', (int) $data['value']);
                    }),

                SelectFilter::make('category_id')
                    ->label('Categoria')
                    ->placeholder('Todas as categorias')
                    ->options(fn (): array => self::parentCategoryOptions())
                    ->searchable()
                    ->preload()
                    ->native(false)
                    ->query(function (Builder $query, array $data): void {
                        if (blank($data['value'] ?? null)) {
                            return;
                        }

                        $categoryIds = self::categoryAndDescendantIds((string) $data['value']);

                        if ($categoryIds === []) {
                            return;
                        }

                        $query->whereIn('category_id', $categoryIds);
                    }),

                SelectFilter::make('person_id')
                    ->label('Pessoa')
                    ->placeholder('Todas as pessoas')
                    ->options(fn (): array => self::personOptions())
                    ->searchable()
                    ->preload()
                    ->native(false)
                    ->query(function (Builder $query, array $data): void {
                        if (blank($data['value'] ?? null)) {
                            return;
                        }

                        $query->where('person_id', $data['value']);
                    }),

                SelectFilter::make('geo_city_id')
                    ->label('Cidade')
                    ->placeholder('Todas as cidades')
                    ->options(fn (): array => self::cityOptions())
                    ->searchable()
                    ->preload()
                    ->native(false)
                    ->query(function (Builder $query, array $data): void {
                        if (blank($data['value'] ?? null)) {
                            return;
                        }

                        $query->where('geo_city_id', $data['value']);
                    }),

                TernaryFilter::make('installment_group_id')
                    ->label('Parceladas')
                    ->placeholder('Todas')
                    ->trueLabel('Parceladas')
                    ->falseLabel('Não parceladas')
                    ->queries(
                        true: fn (Builder $query): Builder => $query->whereNotNull('installment_group_id'),
                        false: fn (Builder $query): Builder => $query->whereNull('installment_group_id'),
                        blank: fn (Builder $query): Builder => $query,
                    ),
            ], layout: FiltersLayout::AboveContent)
            ->filtersFormColumns([
                'default' => 1,
                'md' => 2,
                'xl' => 6,
            ])
            ->deferFilters(false)
            ->recordActions([
                ActionGroup::make([
                    ViewAction::make('mobileView')->tap(LastFinancialUpdate::apply(...))
                        ->label('Visualizar'),
                    EditAction::make('mobileEdit')->tap(LastFinancialUpdate::apply(...))
                        ->label('Editar')
                        ->mutateRecordDataUsing(fn (array $data): array => self::mutateTransactionRecordDataForForm($data))
                        ->mutateDataUsing(fn (array $data): array => self::mutateTransactionFormDataForSave($data))
                        ->using(fn (Transaction $record, array $data): Transaction => app(TransactionService::class)->update(ActiveFinancialAccount::context(), $record, $data)),
                    DeleteAction::make('mobileDelete')
                        ->label('Excluir')
                        ->requiresConfirmation()
                        ->modalHeading('Excluir transação')
                        ->modalDescription(fn (Transaction $record): string => filled($record->installment_group_id)
                            ? 'Esta parcela faz parte de um grupo. A exclusão de parcelas individuais ainda não é permitida para preservar a consistência do plano.'
                            : 'Tem certeza que deseja excluir esta transação?')
                        ->before(function (Transaction $record): void {
                            self::guardGroupedInstallmentDeletion($record);
                        })
                        ->using(fn (Transaction $record): bool => app(TransactionService::class)->delete(ActiveFinancialAccount::context(), $record)),
                ])
                    ->icon('heroicon-m-ellipsis-vertical')
                    ->label('Ações')
                    ->color('gray')
                    ->iconButton()
                    ->extraAttributes([
                        'class' => 'finba-mobile-actions-menu',
                    ]),
                ViewAction::make()->tap(LastFinancialUpdate::apply(...))
                    ->extraAttributes([
                        'class' => 'finba-desktop-record-action',
                    ]),
                EditAction::make()->tap(LastFinancialUpdate::apply(...))
                    ->extraAttributes([
                        'class' => 'finba-desktop-record-action',
                    ])
                    ->mutateRecordDataUsing(fn (array $data): array => self::mutateTransactionRecordDataForForm($data))
                    ->mutateDataUsing(fn (array $data): array => self::mutateTransactionFormDataForSave($data))
                    ->using(fn (Transaction $record, array $data): Transaction => app(TransactionService::class)->update(ActiveFinancialAccount::context(), $record, $data)),
                DeleteAction::make()
                    ->extraAttributes([
                        'class' => 'finba-desktop-record-action',
                    ])
                    ->requiresConfirmation()
                    ->modalHeading('Excluir transação')
                    ->modalDescription(fn (Transaction $record): string => filled($record->installment_group_id)
                        ? 'Esta parcela faz parte de um grupo. A exclusão de parcelas individuais ainda não é permitida para preservar a consistência do plano.'
                        : 'Tem certeza que deseja excluir esta transação?')
                    ->before(function (Transaction $record): void {
                        self::guardGroupedInstallmentDeletion($record);
                    })
                    ->using(fn (Transaction $record): bool => app(TransactionService::class)->delete(ActiveFinancialAccount::context(), $record)),
            ]);

        // ->toolbarActions([
        //     BulkActionGroup::make([
        //         DeleteBulkAction::make()
        //             ->requiresConfirmation(),
        //     ]),
        // ]);
    }

    private static function mutateTransactionRecordDataForForm(array $data): array
    {
        if (($data['type'] ?? null) instanceof TransactionType) {
            $data['type'] = $data['type']->value;
        }

        $category = isset($data['category_id'])
            ? Category::find($data['category_id'])
            : null;

        if ($category?->parent_id) {
            $data['parent_category_id'] = $category->parent_id;
            $data['child_category_id'] = $category->id;
        } else {
            $data['parent_category_id'] = $category?->id;
            $data['child_category_id'] = null;
        }

        if (filled($data['loan_id'] ?? null)) {
            $data['has_loan'] = true;

            $loan = Loan::query()
                ->where('financial_account_id', ActiveFinancialAccount::context()->account->id)
                ->find($data['loan_id']);

            $data['loan_link_kind'] = $loan?->type === LoanType::RECEIVABLE
                ? LoanType::RECEIVABLE->value
                : LoanType::BORROWED->value;
        }

        $geoCityId = isset($data['geo_city_id']) && filled($data['geo_city_id'])
            ? (int) $data['geo_city_id']
            : null;

        return [
            ...$data,
            ...app(GeoCityResolver::class)->formStateFromCityId($geoCityId),
        ];
    }

    public static function mutateTransactionFormDataForSave(array $data): array
    {
        $context = ActiveFinancialAccount::context();
        $references = [
            'category_id' => Category::class, 'parent_category_id' => Category::class,
            'child_category_id' => Category::class, 'person_id' => Person::class, 'loan_id' => Loan::class,
        ];
        foreach ($references as $field => $model) {
            if (filled($id = $data[$field] ?? null)
                && (! is_string($id) || ! Str::isUuid($id) || ! $context->records($model)->whereKey($id)->exists())) {
                throw ValidationException::withMessages(["mountedActions.0.data.{$field}" => 'Selecione um registro da conta ativa.']);
            }
        }

        if (ActiveFinancialAccount::hasAdvancedFeatures()) {
            $data['geo_city_id'] = app(GeoCityResolver::class)->resolveForPersistence($data, required: false);
        } else {
            $data['geo_city_id'] = null;
        }

        unset($data['geo_country_code'], $data['geo_region_id']);

        return app(TransactionService::class)->normalizeFormData($data);
    }

    public static function isReceivableLaterForm(callable $get): bool
    {
        if (! self::userUsesAccountsReceivable()) {
            return false;
        }

        return $get('type') === TransactionType::INCOME->value
            && ($get('payment_mode') ?? IncomePaymentMode::NOW->value) === IncomePaymentMode::LATER->value;
    }

    public static function isInstallmentForm(callable $get): bool
    {
        return ($get('entry_mode') ?? TransactionEntryMode::IMMEDIATE->value) === TransactionEntryMode::INSTALLMENT->value;
    }

    public static function isReceivablePaymentForm(callable $get): bool
    {
        if (! self::userUsesAccountsReceivable()) {
            return false;
        }

        return $get('type') === TransactionType::INCOME->value
            && (bool) $get('has_loan')
            && ($get('loan_link_kind') ?? LoanType::BORROWED->value) === LoanType::RECEIVABLE->value;
    }

    public static function installmentLabel(Transaction $record): ?string
    {
        if (blank($record->installment_group_id) || blank($record->installment_number)) {
            return null;
        }

        $total = $record->installmentGroup?->installments_count;

        if (blank($total)) {
            return "Parcela {$record->installment_number}";
        }

        return "Parcela {$record->installment_number}/{$total}";
    }

    public static function guardGroupedInstallmentDeletion(Transaction $record): void
    {
        if (blank($record->installment_group_id)) {
            return;
        }

        Notification::make()
            ->title('Exclusão bloqueada')
            ->body('Parcelas de um grupo não podem ser excluídas individualmente nesta versão.')
            ->warning()
            ->send();

        throw new Halt;
    }

    public static function makeViewAction(string $name = 'view'): ViewAction
    {
        return ViewAction::make($name)->tap(LastFinancialUpdate::apply(...))
            ->schema(fn (Schema $schema): Schema => static::infolist($schema))
            ->model(static::getModel())
            ->recordTitleAttribute(static::$recordTitleAttribute)
            ->modalCancelActionLabel('Fechar');
    }

    public static function getPages(): array
    {
        return [
            'index' => ManageTransactions::route('/'),
        ];
    }

    private static function formatType(TransactionType|string|null $state): string
    {
        return TransactionType::labelFor($state);
    }

    private static function typeColor(TransactionType|string|null $state): string
    {
        return TransactionType::colorFor($state);
    }

    private static function formatStatus(?string $state): string
    {
        return match ($state) {
            'PAID' => 'Pago',
            'PENDING' => 'Pendente',
            'CANCELED' => 'Cancelado',
            default => $state ?? '-',
        };
    }

    private static function statusColor(?string $state): string
    {
        return match ($state) {
            'PAID' => 'success',
            'PENDING' => 'warning',
            'CANCELED' => 'gray',
            default => 'gray',
        };
    }

    /**
     * @return array{
     *     description: string,
     *     amount: string,
     *     date: string,
     *     category: string,
     *     category_path: string,
     *     person: ?string,
     *     counterparty: string,
     *     purpose: ?string,
     *     type: ?string,
     *     type_icon: string,
     *     type_label: string,
     *     status: ?string,
     *     status_label: string
     * }
     */
    public static function mobileCardData(Transaction $record): array
    {
        $person = $record->person?->name;
        $category = $record->category;
        $categoryPath = self::formatCategoryPath($record);

        return [
            'description' => filled($record->description) ? $record->description : null,
            'amount' => MoneyFormatter::format($record->amount),
            'date' => $record->date?->format('d/m/Y'),
            'category' => $category?->name,
            'category_path' => $categoryPath,
            'person' => $person,
            'city' => self::formatCityDisplay($record),
            'installment' => self::installmentLabel($record),
            'counterparty' => collect([$person, $categoryPath])
                ->filter()
                ->implode(' • ') ?: '-',
            'purpose' => ($record->financialAccount && ContributionSettings::for(ActiveFinancialAccount::context()->account)['enabled']) ? self::formatPurpose($record->purpose) : null,
            'type' => TransactionType::fromState($record->type)?->value,
            'type_icon' => TransactionType::fromState($record->type) === TransactionType::INCOME ? '+' : '-',
            'type_label' => self::formatType($record->type),
            'status' => $record->status,
            'status_label' => self::formatStatus($record->status),
        ];
    }

    private static function formatCategoryPath(Transaction $record): ?string
    {
        $category = $record->category;

        return match (true) {
            $category?->parent !== null => $category->parent->name,
            $category !== null => $category->name,
            default => null,
        };
    }

    private static function formatCityDisplay(Transaction $record): ?string
    {
        $label = app(GeoPresenter::class)->cityRegionLabel($record->geo_city_id);

        if ($label === null || $label === GeoPresenter::UNAVAILABLE || $label === GeoPresenter::MISSING) {
            return $label;
        }

        return $label;
    }

    private static function availableYearOptions(): array
    {
        return Transaction::query()
            ->where('financial_account_id', ActiveFinancialAccount::context()->account->id)
            ->whereNotNull('date')
            ->pluck('date')
            ->map(fn ($date): int => Carbon::parse($date)->year)
            ->unique()
            ->sortDesc()
            ->mapWithKeys(fn (int $year): array => [$year => (string) $year])
            ->all();
    }

    private static function availableMonthOptions(null|int|string $year = null): array
    {
        return Transaction::query()
            ->where('financial_account_id', ActiveFinancialAccount::context()->account->id)
            ->whereNotNull('date')
            ->when(
                filled($year),
                fn (Builder $query): Builder => $query->whereYear('date', (int) $year),
            )
            ->pluck('date')
            ->map(fn ($date): int => Carbon::parse($date)->month)
            ->unique()
            ->sort()
            ->mapWithKeys(fn (int $month): array => [$month => Helpers::monthLabelPtBr($month)])
            ->all();
    }

    private static function parentCategoryOptions(): array
    {
        return Category::query()
            ->where('financial_account_id', ActiveFinancialAccount::context()->account->id)
            ->whereNull('parent_id')
            ->orderBy('name')
            ->pluck('name', 'id')
            ->all();
    }

    /**
     * @return array<int, string>
     */
    private static function categoryAndDescendantIds(string $categoryId): array
    {
        $categories = Category::query()
            ->where('financial_account_id', ActiveFinancialAccount::context()->account->id)
            ->get(['id', 'parent_id']);

        if (! $categories->contains('id', $categoryId)) {
            return [];
        }

        $ids = [$categoryId];

        do {
            $added = false;

            foreach ($categories as $category) {
                if (
                    $category->parent_id
                    && in_array($category->parent_id, $ids, true)
                    && ! in_array($category->id, $ids, true)
                ) {
                    $ids[] = $category->id;
                    $added = true;
                }
            }
        } while ($added);

        return $ids;
    }

    private static function personOptions(): array
    {
        return Person::query()
            ->where('financial_account_id', ActiveFinancialAccount::context()->account->id)
            ->orderBy('name')
            ->pluck('name', 'id')
            ->all();
    }

    /**
     * Distinct Geo city IDs already used by the authenticated user (filter options).
     *
     * @return array<int, string>
     */
    private static function cityOptions(): array
    {
        $ids = Transaction::query()
            ->where('financial_account_id', ActiveFinancialAccount::context()->account->id)
            ->whereNotNull('geo_city_id')
            ->distinct()
            ->orderBy('geo_city_id')
            ->pluck('geo_city_id')
            ->all();

        return app(GeoPresenter::class)->labelsForIds($ids);
    }

    private static function formatPurpose(Purpose|string|null $purpose): ?string
    {
        if ($purpose instanceof Purpose) {
            return $purpose->getLabel();
        }

        return match ($purpose) {
            Purpose::TITHE->value => Purpose::TITHE->getLabel(),
            Purpose::OFFERING->value => Purpose::OFFERING->getLabel(),
            Purpose::FIRSTFRUITS->value => Purpose::FIRSTFRUITS->getLabel(),
            default => null,
        };
    }

    private static function applyTitheDefault(?string $categoryId, ?string $type, callable $set): void
    {
        $set('tithe_eligible', TitheEligibility::forContext(ActiveFinancialAccount::context(), $categoryId, $type));
        $set('tithe_eligibility_changed', true);
    }

    private static function userUsesAccountsReceivable(): bool
    {
        $user = Auth::user();

        return $user !== null && ActiveFinancialAccount::context()->usesAccountsReceivable();
    }

    private static function resolveLoanTypeForTransactionForm(callable $get): ?LoanType
    {
        $transactionType = $get('type');

        if ($transactionType instanceof TransactionType) {
            $transactionType = $transactionType->value;
        }

        return match ($transactionType) {
            TransactionType::EXPENSE->value => LoanType::LENT,
            TransactionType::INCOME->value => $get('loan_link_kind') === LoanType::RECEIVABLE->value
                ? LoanType::RECEIVABLE
                : LoanType::BORROWED,
            default => null,
        };
    }
}
