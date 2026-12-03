<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private const TABLES = [
        'financial_accounts', 'financial_account_memberships', 'financial_account_invitations',
        'categories', 'people', 'category_person', 'contribution_categories',
        'loans', 'commitments', 'commitment_logs', 'commitment_transaction',
        'installment_groups', 'recurring_transactions', 'transactions',
        'tithe_calculations', 'tithe_calculation_transaction', 'tithe_calculation_items',
        'tithe_delivery_allocations', 'tithe_calculation_events',
    ];

    public function up(): void
    {
        $pgsql = DB::getDriverName() === 'pgsql';
        if ($pgsql) {
            DB::unprepared(<<<'SQL'
                CREATE OR REPLACE FUNCTION finba_track_updated_by() RETURNS trigger LANGUAGE plpgsql AS $$
                BEGIN
                    IF TG_OP = 'UPDATE' AND (to_jsonb(OLD) - 'updated_by' - 'updated_at') = (to_jsonb(NEW) - 'updated_by' - 'updated_at') THEN
                        NEW.updated_at := OLD.updated_at;
                        NEW.updated_by := OLD.updated_by;
                    ELSE
                        NEW.updated_at := clock_timestamp();
                        NEW.updated_by := nullif(current_setting('finba.audit_actor', true), '')::uuid;
                    END IF;

                    RETURN NEW;
                END;
                $$;
                SQL);
        }

        foreach (self::TABLES as $table) {
            if (! Schema::hasColumn($table, 'updated_at')) {
                Schema::table($table, fn (Blueprint $blueprint) => $blueprint->timestamp('updated_at')->nullable());
            }

            // Inline REFERENCES on SQLite avoids rebuilding tables with existing integrity triggers.
            $uuid = $pgsql ? 'uuid' : 'varchar';
            DB::statement("ALTER TABLE {$table} ADD COLUMN updated_by {$uuid} NULL REFERENCES users(id) ON DELETE RESTRICT");

            if ($pgsql) {
                DB::statement("CREATE TRIGGER finba_track_updated_by BEFORE INSERT OR UPDATE ON {$table}
                    FOR EACH ROW EXECUTE FUNCTION finba_track_updated_by()");
            } else {
                $columns = array_diff(Schema::getColumnListing($table), ['updated_by', 'updated_at']);
                $changed = implode(' OR ', array_map(fn (string $column) => "NEW.\"{$column}\" IS NOT OLD.\"{$column}\"", $columns));
                DB::statement("CREATE TRIGGER finba_track_{$table}_insert AFTER INSERT ON {$table}
                    BEGIN UPDATE {$table} SET updated_by = finba_audit_actor(), updated_at = finba_audit_time() WHERE rowid = NEW.rowid; END");
                $fields = implode(', ', array_map(fn (string $column) => "\"{$column}\"", $columns));
                DB::statement("CREATE TRIGGER finba_track_{$table}_update AFTER UPDATE OF {$fields} ON {$table}
                    BEGIN UPDATE {$table}
                        SET updated_by = CASE WHEN {$changed} THEN finba_audit_actor() ELSE OLD.updated_by END,
                            updated_at = CASE WHEN {$changed} THEN finba_audit_time() ELSE OLD.updated_at END
                        WHERE rowid = NEW.rowid;
                    END");
            }
        }
    }

    public function down(): void
    {
        $pgsql = DB::getDriverName() === 'pgsql';
        foreach (array_reverse(self::TABLES) as $table) {
            if ($pgsql) {
                DB::statement("DROP TRIGGER finba_track_updated_by ON {$table}");
            } else {
                DB::statement("DROP TRIGGER finba_track_{$table}_insert");
                DB::statement("DROP TRIGGER finba_track_{$table}_update");
            }
            DB::statement("ALTER TABLE {$table} DROP COLUMN updated_by");
        }

        if ($pgsql) {
            DB::statement('DROP FUNCTION finba_track_updated_by()');
        }
        foreach (['category_person', 'contribution_categories', 'commitment_transaction', 'tithe_calculation_transaction',
            'tithe_calculation_items', 'tithe_delivery_allocations', 'tithe_calculation_events'] as $table) {
            DB::statement("ALTER TABLE {$table} DROP COLUMN updated_at");
        }
    }
};
