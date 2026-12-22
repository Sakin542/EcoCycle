<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('smart_bins', function (Blueprint $table) {
            $table->id();
            $table->string('bin_code', 30)->unique();
            $table->foreignId('waste_category_id')->nullable()->constrained()->restrictOnDelete();
            $table->foreignId('address_id')->nullable()->constrained()->nullOnDelete();
            $table->decimal('latitude', 10, 7);
            $table->decimal('longitude', 10, 7);
            $table->decimal('capacity', 8, 2)->comment('litres');
            $table->unsignedTinyInteger('current_fill_percentage')->default(0);
            $table->string('status', 20)->default('active')->index();
            $table->dateTime('last_sensor_update')->nullable();
            $table->timestamps();
            $table->softDeletes();

            $table->index(['latitude', 'longitude']);
            $table->index(['status', 'current_fill_percentage']);
        });

        // Sensor history; smart_bins keeps only the latest values.
        Schema::create('smart_bin_readings', function (Blueprint $table) {
            $table->id();
            $table->foreignId('smart_bin_id')->constrained()->cascadeOnDelete();
            $table->unsignedTinyInteger('fill_percentage');
            $table->unsignedTinyInteger('battery_level')->nullable();
            $table->decimal('temperature', 5, 2)->nullable()->comment('degrees C');
            $table->dateTime('recorded_at');
            $table->timestamp('created_at')->nullable();

            $table->index(['smart_bin_id', 'recorded_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('smart_bin_readings');
        Schema::dropIfExists('smart_bins');
    }
};
