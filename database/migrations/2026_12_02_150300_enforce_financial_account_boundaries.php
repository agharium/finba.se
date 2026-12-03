<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    private const REFERENCES = [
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

    private const ASSOCIATIONS = [
        'category_person' => ['categories', 'category_id', 'people', 'person_id'],
        'commitment_transaction' => ['commitments', 'commitment_id', 'transactions', 'transaction_id'],
        'tithe_calculation_transaction' => ['tithe_calculations', 'tithe_calculation_id', 'transactions', 'transaction_id'],
        'tithe_calculation_items' => ['tithe_calculations', 'tithe_calculation_id', 'transactions', 'transaction_id'],
        'tithe_delivery_allocations' => ['tithe_calculations', 'tithe_calculation_id', 'transactions', 'transaction_id'],
    ];

    public function up(): void
    {
        foreach (self::REFERENCES as $table => $references) {
            DB::table($table)->whereNull('financial_account_id')->update([
                'financial_account_id' => DB::table('financial_accounts')->select('id')
                    ->whereColumn('personal_user_id', $table.'.user_id'),
            ]);

            if (DB::table($table)->whereNull('financial_account_id')->exists()) {
                throw new RuntimeException("Há registros sem conta em {$table}.");
            }
        }

        foreach (self::REFERENCES as $table => $references) {
            $conditions = ['NEW.financial_account_id IS NULL'];
            foreach ($references as $column => $target) {
                $conditions[] = "NEW.{$column} IS NOT NULL AND NOT EXISTS (SELECT 1 FROM {$target} WHERE id = NEW.{$column} AND financial_account_id = NEW.financial_account_id)";
            }
            $this->validateAndInstall($table, $conditions, true);
        }

        foreach (self::ASSOCIATIONS as $table => [$left, $leftKey, $right, $rightKey]) {
            $this->validateAndInstall($table, [
                "NOT EXISTS (SELECT 1 FROM {$left} a JOIN {$right} b ON b.financial_account_id = a.financial_account_id WHERE a.id = NEW.{$leftKey} AND b.id = NEW.{$rightKey})",
            ], false);
        }
    }

    private function validateAndInstall(string $table, array $conditions, bool $owned): void
    {
        $condition = '('.implode(') OR (', $conditions).')';
        $existing = str_replace('NEW.', 'existing.', $condition);

        if (DB::table($table.' as existing')->whereRaw($existing)->exists()) {
            throw new RuntimeException("Há vínculos entre contas ou órfãos em {$table}.");
        }

        if (DB::getDriverName() === 'pgsql') {
            if ($owned) {
                DB::statement("ALTER TABLE {$table} ALTER COLUMN financial_account_id SET NOT NULL");
                $condition .= " OR (TG_OP = 'UPDATE' AND OLD.financial_account_id IS DISTINCT FROM NEW.financial_account_id)";
            }
            DB::unprepared("
                CREATE OR REPLACE FUNCTION finba_account_{$table}() RETURNS trigger LANGUAGE plpgsql AS \$\$
                BEGIN
                    IF {$condition} THEN
                        RAISE EXCEPTION 'Vínculo financeiro inválido em {$table}' USING ERRCODE = '23514';
                    END IF;
                    RETURN NEW;
                END;
                \$\$;
                CREATE TRIGGER finba_account_boundary BEFORE INSERT OR UPDATE ON {$table}
                FOR EACH ROW EXECUTE FUNCTION finba_account_{$table}();
            ");

            return;
        }

        foreach (['insert', 'update'] as $event) {
            $predicate = $condition;
            if ($owned && $event === 'update') {
                $predicate .= ' OR OLD.financial_account_id IS NOT NEW.financial_account_id';
            }
            DB::unprepared("CREATE TRIGGER finba_account_{$table}_{$event} BEFORE {$event} ON {$table}
                WHEN {$predicate} BEGIN SELECT RAISE(ABORT, 'Vínculo financeiro inválido'); END");
        }
    }

    public function down(): void
    {
        foreach (array_keys(self::REFERENCES + self::ASSOCIATIONS) as $table) {
            if (DB::getDriverName() === 'pgsql') {
                DB::statement("DROP TRIGGER finba_account_boundary ON {$table}");
                DB::statement("DROP FUNCTION finba_account_{$table}()");
                if (array_key_exists($table, self::REFERENCES)) {
                    DB::statement("ALTER TABLE {$table} ALTER COLUMN financial_account_id DROP NOT NULL");
                }

                continue;
            }

            DB::statement("DROP TRIGGER finba_account_{$table}_insert");
            DB::statement("DROP TRIGGER finba_account_{$table}_update");
        }
    }
};
