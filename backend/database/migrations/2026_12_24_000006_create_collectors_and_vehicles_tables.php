<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Operational profile of a user with the collection_agent role.
        Schema::create('collectors', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->unique()->constrained()->restrictOnDelete();
            $table->string('employee_code', 30)->unique();
            $table->string('availability_status', 20)->default('off_duty')->index();
            $table->string('verification_status', 20)->default('pending')->index();
            $table->date('joining_date');
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create('vehicles', function (Blueprint $table) {
            $table->id();
            $table->string('vehicle_code', 30)->unique();
            $table->string('registration_number', 40)->unique();
            $table->string('vehicle_type', 20)->index();
            $table->decimal('capacity', 10, 2)->comment('kg');
            $table->string('current_status', 20)->default('available')->index();
            $table->decimal('current_latitude', 10, 7)->nullable();
            $table->decimal('current_longitude', 10, 7)->nullable();
            $table->timestamps();
            $table->softDeletes();
        });

        // Who drove which vehicle, and when. released_at NULL = current assignment.
        Schema::create('collector_vehicle_assignments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('collector_id')->constrained()->restrictOnDelete();
            $table->foreignId('vehicle_id')->constrained()->restrictOnDelete();
            $table->dateTime('assigned_at');
            $table->dateTime('released_at')->nullable();
            $table->string('notes')->nullable();
            $table->timestamps();

            $table->index(['collector_id', 'released_at']);
            $table->index(['vehicle_id', 'released_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('collector_vehicle_assignments');
        Schema::dropIfExists('vehicles');
        Schema::dropIfExists('collectors');
    }
};
