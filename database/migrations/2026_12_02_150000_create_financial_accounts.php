<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('financial_accounts', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->string('name');
            $table->foreignUuid('personal_user_id')->nullable()->unique()->constrained('users')->restrictOnDelete();
            $table->json('settings');
            $table->timestamps();
        });

        Schema::create('financial_account_memberships', function (Blueprint $table): void {
            $table->foreignUuid('financial_account_id')->constrained()->restrictOnDelete();
            $table->foreignUuid('user_id')->constrained()->restrictOnDelete();
            $table->enum('role', ['MASTER', 'MEMBER']);
            $table->timestamps();
            $table->primary(['financial_account_id', 'user_id']);
            $table->index(['user_id', 'financial_account_id'], 'financial_memberships_user_index');
        });
        DB::statement("CREATE UNIQUE INDEX financial_memberships_one_master ON financial_account_memberships (financial_account_id) WHERE role = 'MASTER'");

        DB::table('users')->select(['id', 'settings'])->orderBy('id')->chunkById(500, function ($users): void {
            $accounts = $memberships = [];
            $timestamp = now();
            foreach ($users as $user) {
                $settings = json_decode($user->settings ?? '{}', true, flags: JSON_THROW_ON_ERROR) ?? [];
                $legacy = (bool) ($settings['tither'] ?? false);
                $accountId = (string) Str::uuid();
                $accounts[] = [
                    'id' => $accountId, 'name' => 'Conta pessoal', 'personal_user_id' => $user->id,
                    'settings' => json_encode([
                        'contributions' => array_replace(array_fill_keys(
                            ['enabled', 'tithes', 'offerings', 'firstfruits', 'offering_goal'], $legacy,
                        ), $settings['contributions'] ?? []),
                        'accounts_receivable' => (bool) ($settings['accounts_receivable'] ?? false),
                    ], JSON_THROW_ON_ERROR),
                    'created_at' => $timestamp, 'updated_at' => $timestamp,
                ];
                $memberships[] = [
                    'financial_account_id' => $accountId, 'user_id' => $user->id, 'role' => 'MASTER',
                    'created_at' => $timestamp, 'updated_at' => $timestamp,
                ];
            }
            DB::table('financial_accounts')->insert($accounts);
            DB::table('financial_account_memberships')->insert($memberships);
        });

        if (DB::getDriverName() === 'pgsql') {
            DB::unprepared(<<<'SQL'
                CREATE OR REPLACE FUNCTION finba_check_financial_master() RETURNS trigger LANGUAGE plpgsql AS $$
                DECLARE
                    account_uuid uuid;
                    previous_uuid uuid;
                BEGIN
                    IF TG_TABLE_NAME = 'financial_accounts' THEN
                        account_uuid := NEW.id;
                    ELSE
                        IF TG_OP <> 'DELETE' THEN account_uuid := NEW.financial_account_id; END IF;
                        IF TG_OP <> 'INSERT' THEN previous_uuid := OLD.financial_account_id; END IF;
                    END IF;
                    IF EXISTS (
                        SELECT 1 FROM financial_accounts a
                        WHERE a.id IN (account_uuid, previous_uuid)
                          AND NOT EXISTS (
                            SELECT 1 FROM financial_account_memberships m
                            WHERE m.financial_account_id = a.id AND m.role = 'MASTER'
                          )
                    ) THEN
                        RAISE EXCEPTION 'A financial account requires a master' USING ERRCODE = '23514';
                    END IF;
                    RETURN NULL;
                END;
                $$;
                CREATE CONSTRAINT TRIGGER finba_financial_account_requires_master
                    AFTER INSERT ON financial_accounts DEFERRABLE INITIALLY DEFERRED
                    FOR EACH ROW EXECUTE FUNCTION finba_check_financial_master();
                CREATE CONSTRAINT TRIGGER finba_financial_membership_requires_master
                    AFTER INSERT OR UPDATE OR DELETE ON financial_account_memberships DEFERRABLE INITIALLY DEFERRED
                    FOR EACH ROW EXECUTE FUNCTION finba_check_financial_master();
                SQL);
        }
    }

    public function down(): void
    {
        if (DB::getDriverName() === 'pgsql') {
            DB::statement('DROP TRIGGER finba_financial_membership_requires_master ON financial_account_memberships');
            DB::statement('DROP TRIGGER finba_financial_account_requires_master ON financial_accounts');
            DB::statement('DROP FUNCTION finba_check_financial_master()');
        }

        Schema::dropIfExists('financial_account_memberships');
        Schema::dropIfExists('financial_accounts');
    }
};
