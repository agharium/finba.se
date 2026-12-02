<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('tithe_calculations', function (Blueprint $table): void {
            $table->enum('state', ['OPEN', 'COMPLETED', 'CANCELLED'])->nullable();
            $table->timestamp('completed_at')->nullable();
            $table->foreignUuid('completed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->index(['user_id', 'state', 'period_start'], 'tithe_calculation_state_index');
        });

        Schema::create('tithe_calculation_items', function (Blueprint $table): void {
            $table->foreignUuid('tithe_calculation_id')->constrained()->restrictOnDelete();
            $table->foreignUuid('transaction_id')->constrained()->restrictOnDelete();
            $table->enum('role', ['INCOME', 'DEDUCTION']);
            $table->decimal('amount', 12, 2);
            $table->primary(['tithe_calculation_id', 'transaction_id']);
            $table->index('transaction_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('tithe_calculation_items');
        Schema::table('tithe_calculations', function (Blueprint $table): void {
            $table->dropIndex('tithe_calculation_state_index');
            $table->dropConstrainedForeignId('completed_by');
            $table->dropColumn(['state', 'completed_at']);
        });
    }
};
