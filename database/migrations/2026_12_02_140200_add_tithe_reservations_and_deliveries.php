<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('tithe_calculation_items', function (Blueprint $table): void {
            $table->timestamp('released_at')->nullable();
        });

        Schema::create('tithe_delivery_allocations', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('tithe_calculation_id')->constrained()->restrictOnDelete();
            $table->foreignUuid('transaction_id')->constrained()->restrictOnDelete();
            $table->foreignUuid('confirmed_by')->constrained('users')->restrictOnDelete();
            $table->decimal('amount', 12, 2);
            $table->timestamp('confirmed_at');
            $table->timestamp('released_at')->nullable();
            $table->index(['tithe_calculation_id', 'released_at']);
        });

        Schema::create('tithe_calculation_events', function (Blueprint $table): void {
            $table->bigIncrements('id');
            $table->foreignUuid('tithe_calculation_id')->constrained()->restrictOnDelete();
            $table->foreignUuid('actor_id')->constrained('users')->restrictOnDelete();
            $table->string('action');
            $table->uuid('request_id');
            $table->json('details');
            $table->timestamp('occurred_at');
            $table->unique(['actor_id', 'request_id']);
            $table->index(['tithe_calculation_id', 'id']);
        });

        DB::statement('CREATE UNIQUE INDEX tithe_active_reservation ON tithe_calculation_items (transaction_id) WHERE released_at IS NULL');
        DB::statement('CREATE UNIQUE INDEX tithe_active_delivery ON tithe_delivery_allocations (transaction_id) WHERE released_at IS NULL');
    }

    public function down(): void
    {
        Schema::dropIfExists('tithe_calculation_events');
        Schema::dropIfExists('tithe_delivery_allocations');
        DB::statement('DROP INDEX tithe_active_reservation');
        Schema::table('tithe_calculation_items', fn (Blueprint $table) => $table->dropColumn('released_at'));
    }
};
