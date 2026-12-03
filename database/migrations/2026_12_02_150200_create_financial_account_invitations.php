<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('financial_account_invitations', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('financial_account_id')->constrained()->restrictOnDelete();
            $table->foreignUuid('invited_by')->constrained('users')->restrictOnDelete();
            $table->foreignUuid('accepted_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->string('email', 254);
            $table->string('token_hash', 64)->unique();
            $table->timestamp('expires_at');
            $table->timestamp('accepted_at')->nullable();
            $table->timestamp('revoked_at')->nullable();
            $table->timestamps();
            $table->index(['financial_account_id', 'email']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('financial_account_invitations');
    }
};
