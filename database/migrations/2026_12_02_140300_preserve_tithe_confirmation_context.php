<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('categories', fn (Blueprint $table) => $table->timestamp('archived_at')->nullable());
        Schema::table('tithe_calculation_events', fn (Blueprint $table) => $table->string('intent_hash', 64)->nullable());
        Schema::table('tithe_delivery_allocations', function (Blueprint $table): void {
            $table->uuid('confirmed_category_id')->nullable();
            $table->uuid('confirmed_classification_source_id')->nullable();
            $table->string('confirmed_modality')->nullable();
        });

        if (DB::getDriverName() === 'pgsql') {
            DB::unprepared(<<<'SQL'
                CREATE OR REPLACE FUNCTION finba_guard_category_history() RETURNS trigger LANGUAGE plpgsql AS $$
                BEGIN
                    IF EXISTS (SELECT 1 FROM transactions WHERE category_id = OLD.id)
                        OR EXISTS (SELECT 1 FROM categories WHERE parent_id = OLD.id) THEN
                        RAISE EXCEPTION 'Archive a category with financial history or descendants' USING ERRCODE = '23503';
                    END IF;
                    RETURN OLD;
                END;
                $$;
                CREATE TRIGGER finba_guard_category_history BEFORE DELETE ON categories
                    FOR EACH ROW EXECUTE FUNCTION finba_guard_category_history();
                SQL);
        }
    }

    public function down(): void
    {
        if (DB::getDriverName() === 'pgsql') {
            DB::statement('DROP TRIGGER finba_guard_category_history ON categories');
            DB::statement('DROP FUNCTION finba_guard_category_history()');
        }
        Schema::table('tithe_delivery_allocations', fn (Blueprint $table) => $table->dropColumn([
            'confirmed_category_id', 'confirmed_classification_source_id', 'confirmed_modality',
        ]));
        Schema::table('tithe_calculation_events', fn (Blueprint $table) => $table->dropColumn('intent_hash'));
        Schema::table('categories', fn (Blueprint $table) => $table->dropColumn('archived_at'));
    }
};
