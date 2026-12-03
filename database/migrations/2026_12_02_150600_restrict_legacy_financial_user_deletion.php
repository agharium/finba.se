<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    private const TABLES = [
        'categories', 'people', 'category_person', 'loans', 'commitments', 'installment_groups',
        'recurring_transactions', 'transactions', 'tithe_calculations',
    ];

    public function up(): void
    {
        if (DB::getDriverName() === 'pgsql') {
            $this->replaceForeignKeys('RESTRICT');

            return;
        }

        $hasRecords = implode(' OR ', array_map(
            fn (string $table): string => "EXISTS (SELECT 1 FROM {$table} WHERE user_id = OLD.id)",
            self::TABLES,
        ));
        DB::statement("CREATE TRIGGER finba_protect_legacy_financial_records BEFORE DELETE ON users
            WHEN {$hasRecords} BEGIN SELECT RAISE(ABORT, 'Usuário referenciado por registros financeiros'); END");
    }

    public function down(): void
    {
        if (DB::getDriverName() === 'pgsql') {
            $this->replaceForeignKeys('CASCADE');

            return;
        }

        DB::statement('DROP TRIGGER finba_protect_legacy_financial_records');
    }

    private function replaceForeignKeys(string $action): void
    {
        foreach (self::TABLES as $table) {
            $constraint = DB::selectOne(<<<'SQL'
                SELECT c.conname
                FROM pg_constraint c
                JOIN pg_attribute a ON a.attrelid = c.conrelid AND c.conkey = ARRAY[a.attnum]
                WHERE c.conrelid = to_regclass(?) AND c.confrelid = 'users'::regclass
                  AND c.contype = 'f' AND a.attname = 'user_id'
                SQL, [$table]);
            if (! $constraint) {
                throw new RuntimeException("FK legada de usuário ausente em {$table}.");
            }

            $name = '"'.str_replace('"', '""', $constraint->conname).'"';
            DB::statement("ALTER TABLE {$table} DROP CONSTRAINT {$name}, ADD CONSTRAINT {$name}
                FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE {$action}");
        }
    }
};
