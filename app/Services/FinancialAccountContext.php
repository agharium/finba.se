<?php

namespace App\Services;

use App\Models\Category;
use App\Models\Commitment;
use App\Models\FinancialAccount;
use App\Models\InstallmentGroup;
use App\Models\Loan;
use App\Models\Person;
use App\Models\RecurringTransaction;
use App\Models\TitheCalculation;
use App\Models\Transaction;
use App\Models\User;
use Closure;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final readonly class FinancialAccountContext
{
    public function __construct(public User $actor, public FinancialAccount $account) {}

    public static function forPersonalAccount(User $subject): self
    {
        return new self($subject, $subject->personalFinancialAccount());
    }

    public function recordAttributes(): array
    {
        // The old NOT NULL column is populated with the actor for structural compatibility.
        return ['financial_account_id' => $this->account->id, 'user_id' => $this->actor->id];
    }

    public function assertRecord(Model $record): void
    {
        $this->authorize();
        if (! $record->newQuery()->whereKey($record->getKey())->where('financial_account_id', $this->account->id)->exists()) {
            throw new AuthorizationException;
        }
    }

    public function records(string $model): Builder
    {
        $this->authorize();
        if (! in_array($model, [Category::class, Person::class, Commitment::class, RecurringTransaction::class,
            Transaction::class, InstallmentGroup::class, Loan::class, TitheCalculation::class], true)) {
            throw new \InvalidArgumentException('Modelo financeiro inválido.');
        }

        $query = $model::query();

        return $query->where($query->qualifyColumn('financial_account_id'), $this->account->id)
            ->whereExists(fn ($query) => $query->selectRaw('1')->from('financial_account_memberships')
                ->where('financial_account_id', $this->account->id)->where('user_id', $this->actor->id));
    }

    public function createRecord(string $model, array $data): Model
    {
        $this->assertEditableModel($model);

        return $this->write(fn () => $this->records($model)->create([...$data, ...$this->recordAttributes()]));
    }

    public function updateRecord(Model $record, array $data): Model
    {
        $this->assertEditableModel($record::class);

        return $this->write(function () use ($record, $data): Model {
            $record = $this->records($record::class)->whereKey($record->getKey())->lockForUpdate()->firstOrFail();
            unset($data['financial_account_id'], $data['user_id']);
            $record->update($data);

            return $record;
        });
    }

    private function assertEditableModel(string $model): void
    {
        if (! in_array($model, [Category::class, Person::class, Commitment::class, RecurringTransaction::class], true)) {
            throw new \InvalidArgumentException('Use o serviço específico para modificar este registro financeiro.');
        }
    }

    public function syncPersonCategories(Person $person, array $categoryIds): void
    {
        $this->write(function () use ($person, $categoryIds): void {
            $this->assertRecord($person);
            $uniqueIds = array_values(array_unique($categoryIds));
            if ($this->records(Category::class)->whereNull('parent_id')->whereKey($uniqueIds)->count() !== count($uniqueIds)) {
                throw ValidationException::withMessages(['categories' => __('contributions.invalid_person_categories')]);
            }

            $this->syncCategoryPersonLinks($person->categories(), $uniqueIds);
        });
    }

    public function syncCategoryPeople(Category $category, array $personIds): void
    {
        $this->write(function () use ($category, $personIds): void {
            $this->assertRecord($category);
            $uniqueIds = array_values(array_unique($personIds));
            if ($this->records(Person::class)->whereKey($uniqueIds)->count() !== count($uniqueIds)) {
                throw ValidationException::withMessages(['people' => 'Selecione pessoas da sua conta.']);
            }

            $this->syncCategoryPersonLinks($category->people(), $uniqueIds);
        });
    }

    private function syncCategoryPersonLinks(BelongsToMany $relation, array $ids): void
    {
        $existing = $relation->pluck($relation->getRelated()->getQualifiedKeyName())->all();
        $new = array_fill_keys(array_diff($ids, $existing), ['user_id' => $this->actor->id]);
        $relation->sync($new + array_fill_keys(array_intersect($ids, $existing), []));
    }

    public function timezone(): string
    {
        $this->authorize();

        return $this->account->fresh()->settings['timezone'] ?? config('app.timezone');
    }

    public function usesAccountsReceivable(): bool
    {
        $this->authorize();

        return (bool) ($this->account->fresh()->settings['accounts_receivable'] ?? false);
    }

    public function authorize(bool $master = false): void
    {
        app(FinancialAccounts::class)->authorize($this->actor, $this->account, $master);
    }

    public function write(Closure $operation, bool $master = false, int $attempts = 1): mixed
    {
        return DB::transaction(function () use ($operation, $master): mixed {
            FinancialAccount::query()->whereKey($this->account->getKey())->lockForUpdate()->firstOrFail();
            $this->authorize($master);

            return app(FinancialWriteAudit::class)->as($this->actor->id, $operation);
        }, $attempts);
    }
}
