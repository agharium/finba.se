<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private const RECORDS = [
        'categories' => ['parent_id' => 'categories'],
        'people' => [],
        'loans' => ['person_id' => 'people'],
        'recurring_transactions' => ['category_id' => 'categories', 'person_id' => 'people'],
        'installment_groups' => ['category_id' => 'categories', 'person_id' => 'people'],
        'tithe_calculations' => [],
        'commitments' => ['person_id' => 'people', 'loan_id' => 'loans', 'recurring_transaction_id' => 'recurring_transactions'],
        'transactions' => [
            'category_id' => 'categories', 'person_id' => 'people', 'loan_id' => 'loans',
            'installment_group_id' => 'installment_groups', 'recurring_transaction_id' => 'recurring_transactions',
            'tithe_calculation_id' => 'tithe_calculations',
        ],
    ];

    public function up(): void
    {
        foreach (self::RECORDS as $table => $relations) {
            if (DB::table($table.' as source')->leftJoin('financial_accounts as account', 'account.personal_user_id', '=', 'source.user_id')
                ->whereNull('account.id')->exists()) {
                throw new RuntimeException("Não foi possível identificar a conta pessoal de registros em {$table}.");
            }

            foreach ($relations as $column => $target) {
                if (DB::table($table.' as source')->leftJoin($target.' as target', 'target.id', '=', 'source.'.$column)
                    ->whereNotNull('source.'.$column)->where(fn ($query) => $query
                    ->whereNull('target.id')->orWhereColumn('source.user_id', '<>', 'target.user_id'))->exists()) {
                    throw new RuntimeException("Reconcilie vínculos órfãos ou entre donos em {$table}.{$column}.");
                }
            }
        }

        foreach ([
            'category_person' => ['categories' => 'category_id', 'people' => 'person_id'],
            'commitment_transaction' => ['commitments' => 'commitment_id', 'transactions' => 'transaction_id'],
            'tithe_calculation_transaction' => ['tithe_calculations' => 'tithe_calculation_id', 'transactions' => 'transaction_id'],
            'tithe_calculation_items' => ['tithe_calculations' => 'tithe_calculation_id', 'transactions' => 'transaction_id'],
            'tithe_delivery_allocations' => ['tithe_calculations' => 'tithe_calculation_id', 'transactions' => 'transaction_id'],
        ] as $table => $relations) {
            [$left, $right] = array_keys($relations);
            $query = DB::table($table.' as link')
                ->leftJoin($left.' as a', 'a.id', '=', 'link.'.$relations[$left])
                ->leftJoin($right.' as b', 'b.id', '=', 'link.'.$relations[$right])
                ->where(fn ($query) => $query->whereNull('a.id')->orWhereNull('b.id')->orWhereColumn('a.user_id', '<>', 'b.user_id'));

            if ($table === 'category_person') {
                $query->orWhereColumn('link.user_id', '<>', 'a.user_id');
            }
            if ($query->exists()) {
                throw new RuntimeException("Reconcilie associações órfãs ou entre donos em {$table}.");
            }
        }

        foreach (array_keys(self::RECORDS) as $table) {
            Schema::table($table, function (Blueprint $blueprint): void {
                $blueprint->foreignUuid('financial_account_id')->nullable()->constrained()->restrictOnDelete();
                $blueprint->index('financial_account_id');
            });
            DB::table($table)->update([
                'financial_account_id' => DB::table('financial_accounts')->select('id')
                    ->whereColumn('personal_user_id', $table.'.user_id'),
            ]);
        }
    }

    public function down(): void
    {
        foreach (array_reverse(array_keys(self::RECORDS)) as $table) {
            Schema::table($table, function (Blueprint $blueprint): void {
                $blueprint->dropIndex(['financial_account_id']);
                $blueprint->dropConstrainedForeignId('financial_account_id');
            });
        }
    }
};
