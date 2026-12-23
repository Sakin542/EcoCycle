<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * STEP 13: collection routes. A route groups existing pickups (collection_requests and
 * their collections runs) into one ordered round for a collector and vehicle; it is not a
 * second pickup system. Five tables:
 *  - route_templates / route_template_areas: reusable rounds (weekdays, slot, areas);
 *  - collection_routes: one round on one service date;
 *  - collection_route_stops: the ordered stops. active_request_id is set while the route
 *    is active (draft, assigned, in progress) and is UNIQUE, so the database itself keeps a
 *    pickup on one active route at most, even when two staff members add it at once;
 *  - route_live_positions: ONE row per route with only the collector's latest position.
 *    No movement history is kept; the row is deleted when sharing stops or the route ends.
 * Coordinates are DECIMAL(10,7); distances are DECIMAL km and estimates (straight line).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('route_templates', function (Blueprint $table) {
            $table->id();
            $table->string('name', 120)->unique();
            $table->json('weekdays')->comment('ISO days, 1 = Monday … 7 = Sunday');
            $table->foreignId('pickup_time_slot_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('preferred_collector_id')->nullable()->constrained('collectors')->nullOnDelete();
            $table->foreignId('preferred_vehicle_id')->nullable()->constrained('vehicles')->nullOnDelete();
            $table->string('start_label', 150)->nullable();
            $table->decimal('start_latitude', 10, 7)->nullable();
            $table->decimal('start_longitude', 10, 7)->nullable();
            $table->string('end_label', 150)->nullable();
            $table->decimal('end_latitude', 10, 7)->nullable();
            $table->decimal('end_longitude', 10, 7)->nullable();
            $table->text('notes')->nullable();
            $table->boolean('is_active')->default(true);
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index('is_active');
        });

        Schema::create('route_template_areas', function (Blueprint $table) {
            $table->id();
            $table->foreignId('route_template_id')->constrained()->cascadeOnDelete();
            $table->string('district', 60);
            $table->string('upazila', 60)->nullable()->comment('NULL = every upazila of the district');
            $table->string('area', 120)->nullable()->comment('NULL = every area');
            $table->timestamps();

            $table->index(['route_template_id', 'district']);
        });

        Schema::create('collection_routes', function (Blueprint $table) {
            $table->id();
            $table->string('route_code', 30)->unique();
            $table->string('name', 120);
            $table->date('service_date');
            $table->foreignId('pickup_time_slot_id')->nullable()->constrained()->nullOnDelete()->comment('NULL = the whole day');
            $table->foreignId('collector_id')->nullable()->constrained()->restrictOnDelete();
            $table->foreignId('vehicle_id')->nullable()->constrained()->restrictOnDelete();
            $table->foreignId('route_template_id')->nullable()->constrained()->nullOnDelete()->comment('only where it came from; later template changes never touch the route');
            $table->string('status', 15)->default('draft');
            $table->string('start_label', 150)->nullable();
            $table->decimal('start_latitude', 10, 7)->nullable();
            $table->decimal('start_longitude', 10, 7)->nullable();
            $table->string('end_label', 150)->nullable();
            $table->decimal('end_latitude', 10, 7)->nullable();
            $table->decimal('end_longitude', 10, 7)->nullable();
            $table->dateTime('planned_start_at')->nullable();
            $table->decimal('planned_distance_km', 8, 2)->nullable()->comment('estimate: straight line × road factor');
            $table->unsignedInteger('planned_minutes')->nullable()->comment('estimate: travel + service time');
            $table->foreignId('assigned_by')->nullable()->constrained('users')->nullOnDelete();
            $table->dateTime('assigned_at')->nullable();
            $table->dateTime('started_at')->nullable();
            $table->dateTime('completed_at')->nullable();
            $table->dateTime('cancelled_at')->nullable();
            $table->string('cancellation_reason', 255)->nullable();
            $table->dateTime('location_consent_at')->nullable()->comment('the collector agreed to share their location on this route');
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->text('notes')->nullable();
            $table->timestamps();

            $table->index(['service_date', 'status']);
            $table->index(['collector_id', 'service_date']);
            $table->index(['vehicle_id', 'service_date']);
            // A template makes at most one route per date, however often "create" is pressed.
            $table->unique(['route_template_id', 'service_date']);
        });

        Schema::create('collection_route_stops', function (Blueprint $table) {
            $table->id();
            $table->foreignId('collection_route_id')->constrained()->cascadeOnDelete();
            $table->string('stop_type', 10)->default('pickup')->comment('pickup; bin is added in STEP 16');
            $table->foreignId('collection_request_id')->nullable()->constrained()->restrictOnDelete();
            $table->foreignId('collection_id')->nullable()->constrained()->nullOnDelete()->comment('the pickup run, once a collector is assigned');
            $table->unsignedBigInteger('active_request_id')->nullable()->unique()->comment('= collection_request_id while the route is active');
            $table->unsignedSmallInteger('position');
            $table->decimal('latitude', 10, 7)->nullable()->comment('NULL = location missing');
            $table->decimal('longitude', 10, 7)->nullable();
            $table->dateTime('planned_arrival_at')->nullable();
            $table->unsignedSmallInteger('service_minutes')->default(6);
            $table->string('status', 10)->default('pending');
            $table->dateTime('arrived_at')->nullable();
            $table->dateTime('finished_at')->nullable();
            $table->string('skip_reason', 255)->nullable();
            $table->dateTime('notified_on_way_at')->nullable()->comment('resident told once: on the way');
            $table->dateTime('notified_near_at')->nullable()->comment('resident told once: about 15 minutes away');
            $table->timestamps();

            $table->index(['collection_route_id', 'position']);
            $table->index(['collection_route_id', 'status']);
            $table->index('collection_request_id');
        });

        Schema::create('route_live_positions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('collection_route_id')->unique()->constrained()->cascadeOnDelete();
            $table->decimal('latitude', 10, 7);
            $table->decimal('longitude', 10, 7);
            $table->decimal('accuracy_m', 8, 1)->nullable();
            $table->dateTime('recorded_at');
            $table->timestamps();

            $table->index('recorded_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('route_live_positions');
        Schema::dropIfExists('collection_route_stops');
        Schema::dropIfExists('collection_routes');
        Schema::dropIfExists('route_template_areas');
        Schema::dropIfExists('route_templates');
    }
};
