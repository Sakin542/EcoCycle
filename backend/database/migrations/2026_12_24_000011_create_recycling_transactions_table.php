<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // What a centre received (optionally from a collection) and what came out recycled.
        Schema::create('recycling_transactions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('recycling_center_id')->constrained()->restrictOnDelete();
            $table->foreignId('collection_id')->nullable()->constrained()->restrictOnDelete();
            $table->foreignId('waste_category_id')->constrained()->restrictOnDelete();
            $table->decimal('received_weight', 10, 2)->comment('kg');
            $table->decimal('recycled_weight', 10, 2)->default(0)->comment('kg');
            $table->decimal('rejected_weight', 10, 2)->default(0)->comment('kg');
            $table->string('processing_status', 20)->default('received');
            $table->dateTime('transaction_date');
            $table->timestamps();

            // Explicit names: the generated ones exceed MySQL's 64-character limit.
            $table->index(['recycling_center_id', 'transaction_date'], 'recycling_tx_center_date_index');
            $table->index(['processing_status', 'transaction_date'], 'recycling_tx_status_date_index');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('recycling_transactions');
    }
};
