<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Points ledger. Balance = approved credits - approved debits.
        Schema::create('rewards', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->restrictOnDelete();
            $table->foreignId('collection_id')->nullable()->constrained()->nullOnDelete();
            $table->string('reward_type', 20);
            $table->unsignedInteger('points');
            $table->string('description')->nullable();
            $table->string('transaction_type', 10)->comment('credit | debit');
            $table->string('status', 20)->default('approved');
            $table->dateTime('awarded_at');
            $table->timestamps();

            $table->index(['user_id', 'status', 'transaction_type']);
            $table->index(['user_id', 'awarded_at']);
        });

        // A request to spend points; its debit is a row in `rewards`.
        Schema::create('reward_redemptions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->restrictOnDelete();
            $table->foreignId('reward_id')->nullable()->unique()->constrained()->restrictOnDelete();
            $table->unsignedInteger('points');
            $table->string('redeemed_for', 150);
            $table->string('status', 20)->default('pending');
            $table->dateTime('requested_at');
            $table->dateTime('fulfilled_at')->nullable();
            $table->timestamps();

            $table->index(['user_id', 'status']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('reward_redemptions');
        Schema::dropIfExists('rewards');
    }
};
