<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Quantity of waste attributed to a user, per category (impact statistics).
        Schema::create('waste_transactions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->restrictOnDelete();
            $table->foreignId('waste_category_id')->constrained()->restrictOnDelete();
            $table->foreignId('waste_item_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('collection_id')->nullable()->constrained()->restrictOnDelete();
            $table->decimal('quantity', 10, 2);
            $table->string('unit', 10)->default('kg');
            $table->string('transaction_type', 20);
            $table->dateTime('transaction_date');
            $table->text('notes')->nullable();
            $table->timestamps();

            $table->index(['user_id', 'transaction_date']);
            $table->index(['waste_category_id', 'transaction_date']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('waste_transactions');
    }
};
