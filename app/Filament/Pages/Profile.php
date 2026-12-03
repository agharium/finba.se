<?php

namespace App\Filament\Pages;

use App\Enums\Purpose;
use App\Filament\Forms\UserPreferenceFormFields;
use App\Filament\Support\ActiveFinancialAccount;
use App\Filament\Support\SessionPage;
use App\Models\Category;
use App\Services\ContributionClassification;
use App\Services\UserPreferencesService;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Locked;

class Profile extends SessionPage
{
    protected static string|\BackedEnum|null $navigationIcon = Heroicon::OutlinedUserCircle;

    protected static ?string $navigationLabel = 'Perfil';

    protected static ?string $title = 'Perfil';

    protected static ?string $slug = 'profile';

    protected static ?int $navigationSort = 1000;

    protected string $view = 'filament.pages.profile';

    public ?array $data = [];

    #[Locked]
    public array $financialFormSnapshot = [];

    private const FINANCIAL_FIELDS = ['accounts_receivable', 'contributions', 'classification'];

    public function mount(UserPreferencesService $preferences): void
    {
        $user = auth()->user();

        $this->form->fill([
            'name' => $user->name,
            'username' => $user->username,
            'email' => $user->email,
            ...$preferences->defaultFormState(ActiveFinancialAccount::context()),
            'classification' => collect(app(ContributionClassification::class)->explicitFor(ActiveFinancialAccount::context()))
                ->groupBy(fn ($value) => $value ?? 'NONE', preserveKeys: true)
                ->map(fn ($categories) => $categories->keys()->all())->all(),
        ]);
        $this->financialFormSnapshot = array_intersect_key($this->data, array_flip(self::FINANCIAL_FIELDS));
    }

    public function form(Schema $schema): Schema
    {
        return $schema
            ->statePath('data')
            ->columns(2)
            ->components([
                TextInput::make('name')
                    ->label('Nome')
                    ->required()
                    ->maxLength(255)
                    ->columnSpanFull(),

                TextInput::make('username')
                    ->label('Nome de usuário')
                    ->maxLength(255)
                    ->rule(fn () => Rule::unique('users', 'username')->ignore(auth()->id())),

                TextInput::make('email')
                    ->label('E-mail')
                    ->email()
                    ->required()
                    ->maxLength(255)
                    ->rule(fn () => Rule::unique('users', 'email')->ignore(auth()->id()))
                    ->extraAttributes([
                        'class' => 'finba-mobile-email-spacing',
                    ]),

                Section::make('Localização e idioma')
                    ->schema(UserPreferenceFormFields::locationFields(requireRegion: true, requireCity: true))
                    ->columns(2)
                    ->columnSpanFull(),

                ...collect(UserPreferenceFormFields::featureToggles())
                    ->map(fn ($component) => $component->columnSpanFull())
                    ->all(),
                Section::make('Categorias de contribuições')
                    ->statePath('classification')
                    ->disabled(fn (): bool => ! ActiveFinancialAccount::canAdminister())
                    ->columnSpanFull()
                    ->visible(fn (Get $get): bool => (bool) $get('data.contributions.enabled', isAbsolute: true))
                    ->schema([
                        ...array_map(fn (Purpose $purpose): Select => $this->classificationSelect(
                            $purpose->value, $purpose->getLabel(),
                        )->visible(fn (Get $get): bool => $get('data.contributions.'.match ($purpose) {
                            Purpose::TITHE => 'tithes',
                            Purpose::OFFERING => 'offerings',
                            Purpose::FIRSTFRUITS => 'firstfruits',
                        }, isAbsolute: true)), Purpose::cases()),
                        $this->classificationSelect('NONE', 'Interromper a herança'),
                    ]),
            ]);
    }

    private function classificationSelect(string $key, string $label): Select
    {
        return Select::make($key)->label($label)->multiple()->searchable()->preload()
            ->options(fn (): array => $this->contributionCategoryOptions)
            ->disableOptionWhen(fn (string $value, Get $get): bool => collect(['TITHE', 'OFFERING', 'FIRSTFRUITS', 'NONE'])
                ->reject(fn (string $other): bool => $other === $key)
                ->contains(fn (string $other): bool => in_array($value, $get($other) ?? [], true)));
    }

    #[Computed]
    public function contributionCategoryOptions(): array
    {
        $user = auth()->user();
        $effective = app(ContributionClassification::class)->effectiveFor(ActiveFinancialAccount::context());
        $categories = Category::query()->where('financial_account_id', ActiveFinancialAccount::context()->account->id)->orderBy('name')->get()->keyBy('id');

        return $categories->filter(fn (Category $category) => in_array('EXPENSE', $category->types ?? [], true))
            ->mapWithKeys(function (Category $category) use ($effective, $categories): array {
                $entry = $effective[$category->id] ?? null;
                $suffix = $entry && $entry['source'] !== $category->id
                    ? ' — herda '.Purpose::from($entry['modality'])->getLabel().' de '.$categories[$entry['source']]->name
                    : '';

                return [$category->id => $category->name.$suffix];
            })->all();
    }

    public function save(UserPreferencesService $preferences): void
    {
        if (! ActiveFinancialAccount::canAdminister()
            && array_intersect_key($this->data ?? [], array_flip(self::FINANCIAL_FIELDS)) !== $this->financialFormSnapshot) {
            ActiveFinancialAccount::context()->authorize(master: true);
        }
        $state = $this->form->getState();
        $user = auth()->user();

        try {
            DB::transaction(function () use ($preferences, $user, $state): void {
                $context = ActiveFinancialAccount::context();
                if (ActiveFinancialAccount::canAdminister()) {
                    $preferences->persistPreferences($context, $state, requireCity: true);
                    if (filled($state['classification'] ?? [])) {
                        app(ContributionClassification::class)->save($context, $state['classification']);
                    }
                } else {
                    $preferences->persistPersonalPreferences($user, $state, requireCity: true);
                }

                $user->update([
                    'name' => $state['name'],
                    'username' => $state['username'],
                    'email' => $state['email'],
                ]);
            });
        } catch (ValidationException $exception) {
            throw ValidationException::withMessages(
                collect($exception->errors())->mapWithKeys(
                    fn (array $messages, string $field) => ['data.'.$field => $messages],
                )->all(),
            );
        }

        auth()->setUser(auth()->user()->fresh());

        Notification::make()
            ->title('Perfil atualizado')
            ->success()
            ->send();

        $this->redirect(static::getUrl(), navigate: false);
    }
}
