<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        DB::table('users')->select(['id', 'settings', 'timezone'])->chunkById(500, function ($users): void {
            foreach ($users as $user) {
                $personal = DB::table('financial_accounts')->where('personal_user_id', $user->id)->first();
                if (! $personal) {
                    throw new RuntimeException("Usuário {$user->id} sem conta pessoal.");
                }

                $settings = json_decode($user->settings ?? '{}', true, flags: JSON_THROW_ON_ERROR) ?? [];
                $accountSettings = json_decode($personal->settings, true, flags: JSON_THROW_ON_ERROR);
                if (array_key_exists('tither', $settings) || array_key_exists('contributions', $settings)) {
                    $defaults = array_fill_keys(
                        ['enabled', 'tithes', 'offerings', 'firstfruits', 'offering_goal'], (bool) ($settings['tither'] ?? false),
                    );
                    $accountSettings['contributions'] = array_replace($defaults, $settings['contributions'] ?? []);
                }
                if (array_key_exists('accounts_receivable', $settings)) {
                    $accountSettings['accounts_receivable'] = (bool) $settings['accounts_receivable'];
                }
                if (! empty($user->timezone)) {
                    $accountSettings['timezone'] ??= $user->timezone;
                }

                unset($settings['tither'], $settings['contributions'], $settings['accounts_receivable']);
                DB::table('financial_accounts')->where('id', $personal->id)->update(['settings' => json_encode($accountSettings, JSON_THROW_ON_ERROR)]);
                DB::table('users')->where('id', $user->id)->update(['settings' => json_encode((object) $settings, JSON_THROW_ON_ERROR)]);
            }
        });

        Schema::table('categories', function (Blueprint $table): void {
            $table->unique(['financial_account_id', 'parent_id', 'name'], 'categories_account_parent_name_unique');
        });

        Schema::table('tithe_calculation_events', function (Blueprint $table): void {
            $table->uuid('financial_account_id')->nullable();
        });
        DB::table('tithe_calculation_events')->update([
            'financial_account_id' => DB::table('tithe_calculations')->select('financial_account_id')
                ->whereColumn('id', 'tithe_calculation_events.tithe_calculation_id'),
        ]);

        Schema::table('tithe_calculation_events', function (Blueprint $table): void {
            $table->dropUnique(['actor_id', 'request_id']);
            $table->unique(['financial_account_id', 'actor_id', 'request_id'], 'tithe_events_account_actor_request_unique');
        });

        if (DB::getDriverName() === 'pgsql') {
            DB::statement('ALTER TABLE tithe_calculation_events ALTER COLUMN financial_account_id SET NOT NULL');
            DB::statement('ALTER TABLE tithe_calculations ADD CONSTRAINT tithe_calculations_account_event_reference UNIQUE (financial_account_id, id)');
            DB::statement('ALTER TABLE tithe_calculation_events ADD CONSTRAINT tithe_events_financial_account_reference
                FOREIGN KEY (financial_account_id, tithe_calculation_id) REFERENCES tithe_calculations (financial_account_id, id) ON DELETE RESTRICT');

            return;
        }

        foreach (['insert', 'update'] as $event) {
            DB::unprepared("CREATE TRIGGER finba_tithe_event_account_{$event} BEFORE {$event} ON tithe_calculation_events
                WHEN NEW.financial_account_id IS NULL OR NOT EXISTS (
                    SELECT 1 FROM tithe_calculations WHERE id = NEW.tithe_calculation_id AND financial_account_id = NEW.financial_account_id
                ) BEGIN SELECT RAISE(ABORT, 'Vínculo financeiro inválido'); END");
        }
    }

    public function down(): void
    {
        throw new RuntimeException('O retorno exige reconciliar as configurações das contas e as chaves de operações compartilhadas.');
    }
};
