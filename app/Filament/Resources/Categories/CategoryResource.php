<?php

namespace App\Filament\Resources\Categories;

use App\Enums\TransactionType;
use App\Filament\Forms\TitheEligibilityFields;
use App\Filament\Resources\Categories\Pages\ManageCategories;
use App\Filament\Resources\People\PersonResource;
use App\Filament\Support\ActiveFinancialAccount;
use App\Filament\Support\LastFinancialUpdate;
use App\Filament\Support\SessionResource;
use App\Models\Category;
use App\Models\Person;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Actions\BulkActionGroup;
use Filament\Actions\DeleteAction;
use Filament\Actions\DeleteBulkAction;
use Filament\Actions\EditAction;
use Filament\Actions\ViewAction;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\ToggleButtons;
use Filament\Infolists\Components\TextEntry;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Validation\Rule;

class CategoryResource extends SessionResource
{
    protected static bool $isScopedToTenant = false;

    protected static ?string $model = Category::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedTag;

    protected static ?string $navigationLabel = 'Categorias';

    protected static ?string $modelLabel = 'Categoria';

    protected static ?string $pluralModelLabel = 'Categorias';

    protected static ?string $recordTitleAttribute = 'name';

    protected static ?int $navigationSort = 20;

    public static function getEloquentQuery(): Builder
    {
        return parent::getEloquentQuery()
            ->where('financial_account_id', ActiveFinancialAccount::context()->account->id);
    }

    public static function form(Schema $schema): Schema
    {
        return $schema
            ->components([
                ToggleButtons::make('types')
                    ->label('Tipo')
                    ->options(TransactionType::options())
                    ->icons(TransactionType::icons())
                    ->colors(TransactionType::colors())
                    ->inline()
                    ->grouped()
                    ->required()
                    ->live()
                    ->multiple()
                    ->extraAttributes([
                        'class' => 'finba-full-toggle-buttons',
                    ])
                    ->afterStateUpdated(function (?array $state, callable $get, callable $set): void {
                        $types = $state ?? [];

                        if (blank($types)) {
                            $set('parent_id', null);
                            $set('people', []);

                            return;
                        }

                        $parentId = $get('parent_id');

                        if ($parentId) {
                            $parentStillValid = Category::query()
                                ->where('financial_account_id', ActiveFinancialAccount::context()->account->id)
                                ->whereKey($parentId)
                                ->where(function (Builder $query) use ($types) {
                                    foreach ($types as $type) {
                                        $query->orWhereJsonContains('types', $type);
                                    }
                                })
                                ->exists();

                            if (! $parentStillValid) {
                                $set('parent_id', null);
                            }
                        }

                        $peopleIds = $get('people') ?? [];

                        if (filled($peopleIds)) {
                            $validPeopleIds = Person::query()
                                ->where('financial_account_id', ActiveFinancialAccount::context()->account->id)
                                ->whereIn('id', $peopleIds)
                                ->where(function (Builder $query) use ($types) {
                                    foreach ($types as $type) {
                                        $query->orWhereJsonContains('types', $type);
                                    }
                                })
                                ->pluck('id')
                                ->all();

                            $set('people', $validPeopleIds);
                        }
                    }),

                TextInput::make('name')
                    ->label('Nome')
                    ->required()
                    ->maxLength(255)
                    ->rule(fn (callable $get) => Rule::unique('categories', 'name')
                        ->where('financial_account_id', ActiveFinancialAccount::context()->account->id)
                        ->where(fn ($query) => $get('parent_id')
                            ? $query->where('parent_id', $get('parent_id'))
                            : $query->whereNull('parent_id'))),

                Select::make('parent_id')
                    ->label('Categoria pai')
                    ->relationship(
                        name: 'parent',
                        titleAttribute: 'name',
                        modifyQueryUsing: function (Builder $query, callable $get, ?Category $record): Builder {
                            $query->where('financial_account_id', ActiveFinancialAccount::context()->account->id);

                            if (filled($get('types'))) {
                                $query->where(function (Builder $query) use ($get) {
                                    foreach ($get('types') as $type) {
                                        $query->orWhereJsonContains('types', $type);
                                    }
                                });
                            }

                            if (! $record) {
                                return $query;
                            }

                            return $query->whereNotIn('id', [
                                $record->id,
                                ...$record->descendantsIds(),
                            ]);
                        },
                    )
                    ->live()
                    ->afterStateUpdated(fn (callable $set) => $set('people', []))
                    ->searchable()
                    ->preload()
                    ->nullable()
                    ->disabled(fn (?Category $record): bool => ! Category::query()
                        ->where('financial_account_id', ActiveFinancialAccount::context()->account->id)
                        ->when(
                            $record,
                            fn (Builder $query) => $query->whereNotIn('id', [
                                $record->id,
                                ...$record->descendantsIds(),
                            ]),
                        )
                        ->exists())
                    ->helperText(fn (?Category $record): ?string => ! Category::query()
                        ->where('financial_account_id', ActiveFinancialAccount::context()->account->id)
                        ->when(
                            $record,
                            fn (Builder $query) => $query->whereNotIn('id', [
                                $record->id,
                                ...$record->descendantsIds(),
                            ]),
                        )
                        ->exists()
                            ? 'Nenhuma categoria disponível para vincular como pai.'
                            : null),

                PersonResource::withQuickCreate(
                    Select::make('people')
                        ->label('Pessoas vinculadas')
                        ->relationship(
                            name: 'people',
                            titleAttribute: 'name',
                            modifyQueryUsing: fn (Builder $query, callable $get) => $query
                                ->where('people.financial_account_id', ActiveFinancialAccount::context()->account->id)
                                ->when(
                                    filled($get('types')),
                                    fn (Builder $query) => $query->where(function (Builder $query) use ($get) {
                                        foreach ($get('types') as $type) {
                                            $query->orWhereJsonContains('people.types', $type);
                                        }
                                    }),
                                )
                                ->orderBy('people.name'),
                        )
                        ->saveRelationshipsUsing(fn (Category $record, ?array $state) => ActiveFinancialAccount::context()
                            ->syncCategoryPeople($record, $state ?? []))
                        ->multiple()
                        ->searchable()
                        ->preload()
                        ->native(false)
                        ->disabled(fn (callable $get): bool => blank($get('types')) || filled($get('parent_id')))
                        ->visible(fn (): bool => ActiveFinancialAccount::hasAdvancedFeatures())
                        ->helperText(fn (callable $get): string => filled($get('parent_id'))
                            ? 'Subcategorias não podem ser vinculadas diretamente a pessoas. Vincule a categoria pai.'
                            : 'Quando esta categoria for usada em uma transação, estas pessoas estarão relacionadas a ela.'),
                    fn (Select $component): array => ($component->getGetCallback())('types') ?? [],
                ),

                ...TitheEligibilityFields::category(),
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

                TextEntry::make('parent.name')
                    ->label('Categoria pai')
                    ->placeholder('-'),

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

                TextColumn::make('parent.name')
                    ->label('Categoria pai')
                    ->placeholder('-')
                    ->searchable()
                    ->sortable(),

                TextColumn::make('created_at')
                    ->label('Criado em')
                    ->dateTime()
                    ->sortable()
                    ->toggleable(isToggledHiddenByDefault: true),

                TextColumn::make('archived_at')->label('Arquivada em')->dateTime()->toggleable(),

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
                EditAction::make()->tap(LastFinancialUpdate::apply(...))->using(fn (Category $record, array $data): Category => ActiveFinancialAccount::context()->updateRecord($record, $data)),
                Action::make('archive')->label('Arquivar')->requiresConfirmation()
                    ->visible(fn (Category $record): bool => $record->archived_at === null)
                    ->action(function (Category $record): bool {
                        $context = ActiveFinancialAccount::context();

                        return $context->write(function () use ($context, $record): bool {
                            $context->assertRecord($record);

                            return $record->archive();
                        });
                    }),
                DeleteAction::make()
                    ->requiresConfirmation()
                    ->modalHeading('Excluir categoria')
                    ->modalDescription('Tem certeza que deseja excluir esta categoria?')
                    ->visible(fn (Category $record): bool => ! $record->transactions()->exists() && ! $record->children()->exists()),
            ])
            ->toolbarActions([
                BulkActionGroup::make([DeleteBulkAction::make()->requiresConfirmation()]),
            ]);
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
            'index' => ManageCategories::route('/'),
        ];
    }
}
