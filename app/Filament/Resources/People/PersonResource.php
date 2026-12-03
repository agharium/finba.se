<?php

namespace App\Filament\Resources\People;

use App\Enums\Gender;
use App\Enums\TransactionType;
use App\Filament\Resources\People\Pages\ManagePeople;
use App\Filament\Support\ActiveFinancialAccount;
use App\Filament\Support\LastFinancialUpdate;
use App\Filament\Support\SessionResource;
use App\Models\Category;
use App\Models\Person;
use App\Support\Geo\Support\GeoCityResolver;
use App\Support\Geo\Support\GeoFields;
use App\Support\Geo\Support\GeoPresenter;
use BackedEnum;
use Closure;
use Filament\Actions\Action;
use Filament\Actions\BulkActionGroup;
use Filament\Actions\DeleteAction;
use Filament\Actions\DeleteBulkAction;
use Filament\Actions\EditAction;
use Filament\Actions\ViewAction;
use Filament\Forms\Components\CheckboxList;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Infolists\Components\TextEntry;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class PersonResource extends SessionResource
{
    protected static bool $isScopedToTenant = false;

    protected static ?string $model = Person::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedUserGroup;

    protected static ?string $navigationLabel = 'Pessoas';

    protected static ?string $modelLabel = 'Pessoa';

    protected static ?string $pluralModelLabel = 'Pessoas';

    protected static ?string $recordTitleAttribute = 'name';

    protected static ?int $navigationSort = 30;

    public static function shouldRegisterNavigation(): bool
    {
        return ActiveFinancialAccount::hasAdvancedFeatures();
    }

    public static function getEloquentQuery(): Builder
    {
        return parent::getEloquentQuery()
            ->where('financial_account_id', ActiveFinancialAccount::context()->account->id);
    }

    public static function form(Schema $schema): Schema
    {
        return $schema
            ->components([
                Grid::make(2)
                    ->columnSpanFull()
                    ->schema([
                        TextInput::make('name')
                            ->label('Nome')
                            ->required()
                            ->maxLength(255),

                        Select::make('gender')
                            ->options([
                                Gender::MALE->value => __('people.gender.male'),
                                Gender::FEMALE->value => __('people.gender.female'),
                                Gender::OTHER->value => __('people.gender.other'),
                            ])
                            ->native(false),
                    ]),

                CheckboxList::make('types')
                    ->label('Tipos')
                    ->options(TransactionType::options())
                    ->columns(2)
                    ->required()
                    ->minItems(1)
                    ->live()
                    ->afterStateUpdated(fn (callable $set) => $set('categories', [])),

                Select::make('categories')
                    ->label('Categorias vinculadas')
                    ->helperText('Quando esta pessoa for selecionada em uma transação, estas categorias serão disponibilizadas.')
                    ->relationship(
                        name: 'categories',
                        titleAttribute: 'name',
                        modifyQueryUsing: fn (Builder $query, callable $get) => $query
                            ->where('categories.financial_account_id', ActiveFinancialAccount::context()->account->id)
                            ->whereNull('categories.parent_id')
                            ->when(
                                filled($get('types')),
                                fn (Builder $query) => $query->where(function (Builder $query) use ($get) {
                                    foreach ($get('types') as $type) {
                                        $query->orWhereJsonContains('categories.types', $type);
                                    }
                                }),
                            )
                            ->orderBy('categories.name'),
                    )
                    ->multiple()
                    ->dehydrated()
                    ->rule(fn () => Rule::exists('categories', 'id')->where('financial_account_id', ActiveFinancialAccount::context()->account->id)->whereNull('parent_id'))
                    ->saveRelationshipsUsing(null)
                    ->searchable()
                    ->preload()
                    ->columnSpanFull()
                    ->disabled(fn (callable $get): bool => blank($get('types')))
                    ->visible(fn (): bool => ActiveFinancialAccount::hasAdvancedFeatures()),

                ...GeoFields::cascade(
                    visible: fn (): bool => ActiveFinancialAccount::hasAdvancedFeatures(),
                ),
            ]);
    }

    public static function infolist(Schema $schema): Schema
    {
        return $schema
            ->components([
                TextEntry::make('name')
                    ->label('Nome'),

                TextEntry::make('types')
                    ->label('Tipo')
                    ->badge()
                    ->formatStateUsing(fn (array|string|null $state): string => self::formatTypes($state)),

                TextEntry::make('geo_city_id')
                    ->label('Cidade')
                    ->formatStateUsing(fn (?int $state): ?string => app(GeoPresenter::class)->fullLabel($state))
                    ->placeholder('-')
                    ->visible(fn (): bool => ActiveFinancialAccount::hasAdvancedFeatures()),

                TextEntry::make('created_at')
                    ->label('Criado em')
                    ->dateTime()
                    ->placeholder('-'),

                TextEntry::make('updated_at')
                    ->label('Atualizado em')
                    ->dateTime()
                    ->placeholder('-'),
            ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->recordTitleAttribute('name')
            ->defaultSort('name')
            ->columns([
                TextColumn::make('name')
                    ->label('Nome')
                    ->searchable()
                    ->sortable(),

                TextColumn::make('types')
                    ->label('Tipo')
                    ->badge()
                    ->formatStateUsing(fn (array|string|null $state): string => self::formatTypes($state))
                    ->color(fn (array|string|null $state): string => self::typesColor($state)),

                TextColumn::make('geo_city_id')
                    ->label('Cidade')
                    ->formatStateUsing(fn (?int $state): ?string => app(GeoPresenter::class)->cityLabel($state))
                    ->placeholder('-')
                    ->visible(fn (): bool => ActiveFinancialAccount::hasAdvancedFeatures()),

                TextColumn::make('created_at')
                    ->label('Criado em')
                    ->dateTime()
                    ->sortable()
                    ->toggleable(isToggledHiddenByDefault: true),

                TextColumn::make('updated_at')
                    ->label('Atualizado em')
                    ->dateTime()
                    ->sortable()
                    ->toggleable(isToggledHiddenByDefault: true),
            ])
            ->filters([
                //
            ])
            ->recordActions([
                ViewAction::make()->tap(LastFinancialUpdate::apply(...)),
                EditAction::make()->tap(LastFinancialUpdate::apply(...))
                    ->fillForm(fn (Person $record): array => [
                        'name' => $record->name,
                        'types' => $record->types,
                        'categories' => $record->categories()->pluck('categories.id')->all(),
                        ...app(GeoCityResolver::class)->formStateFromCityId($record->geo_city_id),
                    ])
                    ->using(fn (Person $record, array $data): Person => self::savePerson($record, $data)),
                DeleteAction::make()
                    ->requiresConfirmation()
                    ->modalHeading('Excluir pessoa')
                    ->modalDescription('Tem certeza que deseja excluir esta pessoa?'),
            ])
            ->toolbarActions([
                BulkActionGroup::make([
                    DeleteBulkAction::make()
                        ->requiresConfirmation(),
                ]),
            ]);
    }

    /** @param Closure(Select): array $compatibleTypes */
    public static function withQuickCreate(Select $select, Closure $compatibleTypes): Select
    {
        $canCreate = fn (Select $component): bool => ActiveFinancialAccount::hasAdvancedFeatures()
            && self::canCreate()
            && ! $component->isDisabled()
            && $compatibleTypes($component) !== [];

        return $select
            ->registerActions([
                Action::make('createPerson')
                    ->label(__('contributions.quick_create_person'))
                    ->link()
                    ->icon(Heroicon::Plus)
                    ->authorize($canCreate)
                    ->modalHeading(__('contributions.quick_create_person'))
                    ->schema(fn (Schema $schema): Schema => self::form($schema->model(Person::class)))
                    ->fillForm(fn (Select $component): array => ['types' => $compatibleTypes($component)])
                    ->action(function (Select $component, Schema $schema, array $data) use ($canCreate, $compatibleTypes): void {
                        abort_unless($canCreate($component), 403);

                        if (array_intersect($compatibleTypes($component), $data['types']) === []) {
                            throw ValidationException::withMessages([$schema->getStatePath().'.types' => __('contributions.incompatible_person_types')]);
                        }

                        $person = self::createPerson($data);

                        $component->state($component->isMultiple()
                            ? [...$component->getState(), $person->getKey()]
                            : $person->getKey());
                        $component->refreshSelectedOptionLabel();
                    }),
            ])
            ->belowContent(fn (Select $component): ?Action => $component->getAction('createPerson'));
    }

    public static function createPerson(array $data): Person
    {
        return self::savePerson(new Person(ActiveFinancialAccount::context()->recordAttributes()), $data);
    }

    public static function savePerson(Person $record, array $data): Person
    {
        $context = ActiveFinancialAccount::context();
        if ($record->exists) {
            $context->assertRecord($record);
        }
        $categoryIds = isset($data['categories']) ? array_unique($data['categories']) : null;

        if (filled($categoryIds)) {
            $ownedCategoryCount = $context->records(Category::class)
                ->whereNull('parent_id')
                ->whereKey($categoryIds)
                ->count();

            if ($ownedCategoryCount !== count($categoryIds)) {
                throw ValidationException::withMessages(['categories' => __('contributions.invalid_person_categories')]);
            }
        }

        if (ActiveFinancialAccount::hasAdvancedFeatures()) {
            $data['geo_city_id'] = app(GeoCityResolver::class)->resolveForPersistence($data, required: false);
        } else {
            $data['geo_city_id'] = null;
        }

        unset($data['financial_account_id'], $data['categories'], $data['geo_country_code'], $data['geo_region_id'], $data['user_id']);

        return $context->write(function () use ($context, $record, $data, $categoryIds): Person {
            if ($record->exists) {
                $context->assertRecord($record);
            }
            $record->fill($data)->save();
            if ($categoryIds !== null) {
                $context->syncPersonCategories($record, $categoryIds);
            }

            return $record;
        });
    }

    private static function formatTypes(array|string|null $state): string
    {
        return TransactionType::listLabel($state);
    }

    private static function typesColor(array|string|null $state): string
    {
        return TransactionType::listColor($state);
    }

    public static function getPages(): array
    {
        return [
            'index' => ManagePeople::route('/'),
        ];
    }
}
