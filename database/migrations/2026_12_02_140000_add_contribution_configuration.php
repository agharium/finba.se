<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('categories', function (Blueprint $table): void {
            $table->boolean('tithe_income_default')->default(false);
            $table->boolean('tithe_expense_default')->default(false);
        });

        Schema::table('transactions', function (Blueprint $table): void {
            $table->boolean('tithe_eligible')->nullable();
        });

        Schema::create('contribution_categories', function (Blueprint $table): void {
            $table->foreignUuid('category_id')->primary()->constrained()->cascadeOnDelete();
            $table->enum('modality', ['TITHE', 'OFFERING', 'FIRSTFRUITS'])->nullable();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('contribution_categories');
        Schema::table('transactions', fn (Blueprint $table) => $table->dropColumn('tithe_eligible'));
        Schema::table('categories', fn (Blueprint $table) => $table->dropColumn(['tithe_income_default', 'tithe_expense_default']));
    }
};
