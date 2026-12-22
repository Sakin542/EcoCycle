<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // One physical collection run fulfilling a request (a failed run may be retried).
        Schema::create('collections', function (Blueprint $table) {
            $table->id();
            $table->foreignId('collection_request_id')->constrained()->restrictOnDelete();
            $table->foreignId('collector_id')->constrained()->restrictOnDelete();
            $table->foreignId('vehicle_id')->nullable()->constrained()->restrictOnDelete();
            $table->dateTime('actual_collection_date')->nullable();
            $table->decimal('actual_weight', 10, 2)->nullable()->comment('kg');
            $table->string('collection_status', 20)->default('scheduled');
            $table->text('notes')->nullable();
            $table->string('proof_image_path')->nullable();
            $table->timestamps();

            $table->index(['collector_id', 'collection_status']);
            $table->index(['collection_status', 'actual_collection_date']);
        });

        // The journey of a collection: append-only checkpoints.
        Schema::create('waste_tracking', function (Blueprint $table) {
            $table->id();
            $table->foreignId('collection_id')->constrained()->cascadeOnDelete();
            $table->string('status', 20);
            $table->decimal('latitude', 10, 7)->nullable();
            $table->decimal('longitude', 10, 7)->nullable();
            $table->string('location_description')->nullable();
            $table->dateTime('recorded_at');
            $table->timestamps();

            $table->index(['collection_id', 'recorded_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('waste_tracking');
        Schema::dropIfExists('collections');
    }
};
