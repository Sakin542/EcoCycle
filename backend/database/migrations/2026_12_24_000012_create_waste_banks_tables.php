<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // A resident's waste-bank account. The balances cache the ledger below.
        Schema::create('waste_banks', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->unique()->constrained()->restrictOnDelete();
            $table->decimal('current_balance', 12, 2)->default(0)->comment('BDT');
            $table->decimal('total_deposited', 12, 2)->default(0);
            $table->decimal('total_redeemed', 12, 2)->default(0);
            $table->string('status', 20)->default('active')->index();
            $table->timestamps();
        });

        // Append-only ledger: every balance change is a row, never updated or deleted.
        Schema::create('waste_bank_transactions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('waste_bank_id')->constrained()->restrictOnDelete();
            $table->string('transaction_type', 20);
            $table->string('direction', 10)->comment('credit | debit');
            $table->decimal('amount', 12, 2);
            $table->decimal('balance_after', 12, 2);
            $table->foreignId('collection_id')->nullable()->constrained()->restrictOnDelete();
            $table->string('description')->nullable();
            $table->dateTime('transacted_at');
            $table->timestamp('created_at')->nullable();

            $table->index(['waste_bank_id', 'transacted_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('waste_bank_transactions');
        Schema::dropIfExists('waste_banks');
    }
};
