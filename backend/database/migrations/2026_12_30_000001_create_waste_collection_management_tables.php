<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * STEP 10: waste collection management.
 *
 *  - pickup_time_slots: configurable windows with capacity, operating days and service districts.
 *  - collection_requests gains what a booking needs (category, item, quantity, type, slot,
 *    approval and cancellation fields). The existing requested_date is the pickup date and
 *    notes holds the resident's special instructions.
 *  - collections (one physical run) gains its schedule, assigner and progress timestamps.
 *  - collection_assignments: collector/vehicle assignment history per run.
 *  - collection_status_histories: every status change of a request or run, with who and why.
 *  - recurring_pickup_schedules and recurring_pickup_generations (one row per occurrence,
 *    unique, so a schedule can never generate the same date twice).
 *  - missed_pickup_reports: at most one active report per request.
 *
 * History rows use RESTRICT foreign keys; requests, users and addresses are soft deleted.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('pickup_time_slots', function (Blueprint $table) {
            $table->id();
            $table->string('name', 60);
            $table->time('start_time');
            $table->time('end_time');
            $table->unsignedSmallInteger('capacity');                // bookings per date
            $table->json('operating_days');                          // ISO weekdays, 1 = Monday … 7 = Sunday
            $table->json('service_districts')->nullable();           // NULL = every district
            $table->boolean('is_active')->default(true);
            $table->unsignedSmallInteger('sort_order')->default(0);
            $table->timestamps();

            $table->index(['is_active', 'sort_order']);
        });

        Schema::create('recurring_pickup_schedules', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->restrictOnDelete();
            $table->foreignId('address_id')->constrained()->restrictOnDelete();
            $table->foreignId('waste_category_id')->constrained()->restrictOnDelete();
            $table->foreignId('waste_item_id')->nullable()->constrained()->nullOnDelete();
            $table->string('request_type', 20)->default('regular_household');
            $table->decimal('estimated_quantity', 10, 2)->nullable();
            $table->string('quantity_unit', 10)->nullable();
            $table->text('notes')->nullable();
            $table->string('recurrence_type', 15);
            $table->unsignedSmallInteger('recurrence_interval')->default(1); // days for custom; multiplier otherwise
            $table->unsignedTinyInteger('preferred_weekday')->nullable();    // ISO 1–7 for weekly / biweekly
            $table->unsignedTinyInteger('preferred_day_of_month')->nullable(); // 1–28 for monthly
            $table->foreignId('preferred_time_slot_id')->constrained('pickup_time_slots')->restrictOnDelete();
            $table->date('start_date');
            $table->date('end_date')->nullable();
            $table->date('next_scheduled_at')->nullable();
            $table->string('status', 15)->default('active');
            $table->dateTime('paused_at')->nullable();
            $table->dateTime('cancelled_at')->nullable();
            $table->timestamps();

            $table->index(['status', 'next_scheduled_at']);
            $table->index(['user_id', 'status']);
        });

        Schema::table('collection_requests', function (Blueprint $table) {
            $table->string('request_type', 20)->default('regular_household')->after('address_id');
            $table->foreignId('waste_category_id')->nullable()->after('request_type')->constrained()->restrictOnDelete();
            $table->foreignId('waste_item_id')->nullable()->after('waste_category_id')->constrained()->nullOnDelete();
            $table->text('waste_description')->nullable()->after('waste_item_id');
            $table->decimal('estimated_quantity', 10, 2)->nullable()->after('waste_description');
            $table->string('quantity_unit', 10)->nullable()->after('estimated_quantity');
            $table->foreignId('pickup_time_slot_id')->nullable()->after('preferred_time')->constrained()->restrictOnDelete();
            $table->foreignId('recurring_pickup_schedule_id')->nullable()->after('pickup_time_slot_id')->constrained()->nullOnDelete();
            $table->foreignId('waste_report_id')->nullable()->after('recurring_pickup_schedule_id')->constrained()->nullOnDelete();
            $table->foreignId('approved_by')->nullable()->after('status')->constrained('users')->nullOnDelete();
            $table->dateTime('approved_at')->nullable()->after('approved_by');
            $table->text('rejection_reason')->nullable()->after('approved_at');
            $table->dateTime('scheduled_at')->nullable()->after('rejection_reason');
            $table->dateTime('completed_at')->nullable()->after('scheduled_at');
            $table->dateTime('cancelled_at')->nullable()->after('completed_at');
            $table->text('cancellation_reason')->nullable()->after('cancelled_at');
            $table->unsignedSmallInteger('reschedule_count')->default(0)->after('cancellation_reason');

            // Capacity is counted per slot and date among requests that still hold a booking.
            $table->index(['pickup_time_slot_id', 'requested_date', 'status'], 'collection_requests_slot_date_status_index');
            $table->index(['request_type', 'status']);
        });

        Schema::table('collections', function (Blueprint $table) {
            $table->date('scheduled_date')->nullable()->after('vehicle_id');
            $table->foreignId('pickup_time_slot_id')->nullable()->after('scheduled_date')->constrained()->restrictOnDelete();
            $table->foreignId('assigned_by')->nullable()->after('pickup_time_slot_id')->constrained('users')->nullOnDelete();
            $table->dateTime('assigned_at')->nullable()->after('assigned_by');
            $table->dateTime('en_route_at')->nullable()->after('assigned_at');
            $table->dateTime('arrived_at')->nullable()->after('en_route_at');
            $table->dateTime('collecting_at')->nullable()->after('arrived_at');
            $table->dateTime('completed_at')->nullable()->after('collecting_at');
            $table->decimal('actual_quantity', 10, 2)->nullable()->after('actual_weight');
            $table->string('failure_reason', 255)->nullable()->after('notes');

            $table->index(['collector_id', 'scheduled_date', 'pickup_time_slot_id'], 'collections_collector_slot_index');
            $table->index(['vehicle_id', 'scheduled_date', 'pickup_time_slot_id'], 'collections_vehicle_slot_index');
        });

        Schema::create('collection_assignments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('collection_id')->constrained()->restrictOnDelete();
            $table->foreignId('collector_id')->constrained()->restrictOnDelete();
            $table->foreignId('vehicle_id')->nullable()->constrained()->restrictOnDelete();
            $table->foreignId('assigned_by')->nullable()->constrained('users')->nullOnDelete();
            $table->dateTime('assigned_at');
            $table->dateTime('unassigned_at')->nullable();
            $table->string('assignment_status', 15)->default('active');
            $table->string('notes', 500)->nullable();
            $table->timestamps();

            $table->index(['collection_id', 'assignment_status']);
            $table->index(['collector_id', 'assigned_at']);
        });

        Schema::create('collection_status_histories', function (Blueprint $table) {
            $table->id();
            $table->foreignId('collection_request_id')->constrained()->restrictOnDelete();
            $table->foreignId('collection_id')->nullable()->constrained()->restrictOnDelete();
            $table->foreignId('changed_by')->nullable()->constrained('users')->nullOnDelete();
            // status | rescheduled | assignment | missed_report | note
            $table->string('event', 20)->default('status');
            $table->string('old_status', 25)->nullable();
            $table->string('new_status', 25);
            $table->text('notes')->nullable();
            $table->timestamp('created_at')->useCurrent();

            $table->index(['collection_request_id', 'created_at'], 'collection_status_histories_request_created_index');
        });

        Schema::create('recurring_pickup_generations', function (Blueprint $table) {
            $table->id();
            $table->foreignId('recurring_pickup_schedule_id')->constrained(indexName: 'recurring_generations_schedule_foreign')->restrictOnDelete();
            $table->foreignId('collection_request_id')->nullable()->constrained()->nullOnDelete();
            $table->date('scheduled_for');
            $table->string('generation_status', 15);
            $table->text('error_message')->nullable();
            $table->timestamp('created_at')->useCurrent();

            // The idempotency key: one row per schedule and occurrence date.
            $table->unique(['recurring_pickup_schedule_id', 'scheduled_for'], 'recurring_generations_schedule_date_unique');
            $table->index(['generation_status', 'created_at']);
        });

        Schema::create('missed_pickup_reports', function (Blueprint $table) {
            $table->id();
            $table->foreignId('collection_request_id')->constrained()->restrictOnDelete();
            $table->foreignId('collection_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('user_id')->constrained()->restrictOnDelete();
            $table->string('reason', 25);
            $table->text('description');
            $table->string('image_path')->nullable();
            $table->string('status', 15)->default('reported');
            $table->foreignId('reviewed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->dateTime('reviewed_at')->nullable();
            $table->text('review_notes')->nullable();
            $table->text('resolution_notes')->nullable();
            $table->dateTime('resolved_at')->nullable();
            $table->timestamps();

            // One active (reported / under review / confirmed) report per request.
            $table->unsignedTinyInteger('active_slot')->nullable()
                ->storedAs("CASE WHEN status IN ('reported', 'under_review', 'confirmed') THEN 1 ELSE NULL END");
            $table->unique(['collection_request_id', 'active_slot']);
            $table->index(['status', 'created_at']);
            $table->index(['user_id', 'created_at']);
        });

        // Existing requests: a first history row so every request has a recorded start.
        foreach (DB::table('collection_requests')->orderBy('id')->get(['id', 'user_id', 'status', 'created_at']) as $request) {
            DB::table('collection_status_histories')->insert([
                'collection_request_id' => $request->id,
                'changed_by' => $request->user_id,
                'event' => 'status',
                'old_status' => null,
                'new_status' => $request->status,
                'notes' => 'Status carried over from before STEP 10.',
                'created_at' => $request->created_at ?? now(),
            ]);
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('missed_pickup_reports');
        Schema::dropIfExists('recurring_pickup_generations');
        Schema::dropIfExists('collection_status_histories');
        Schema::dropIfExists('collection_assignments');

        Schema::table('collections', function (Blueprint $table) {
            // MySQL may use the composite index for the vehicle_id foreign key; give it its own first.
            $table->index('vehicle_id');
            $table->dropIndex('collections_collector_slot_index');
            $table->dropIndex('collections_vehicle_slot_index');
            $table->dropConstrainedForeignId('pickup_time_slot_id');
            $table->dropConstrainedForeignId('assigned_by');
            $table->dropColumn(['scheduled_date', 'assigned_at', 'en_route_at', 'arrived_at', 'collecting_at', 'completed_at', 'actual_quantity', 'failure_reason']);
        });

        Schema::table('collection_requests', function (Blueprint $table) {
            // The slot foreign key may be backed by the composite index: drop the key first.
            $table->dropForeign(['pickup_time_slot_id']);
            $table->dropIndex('collection_requests_slot_date_status_index');
            $table->dropIndex(['request_type', 'status']);
            foreach (['waste_category_id', 'waste_item_id', 'recurring_pickup_schedule_id', 'waste_report_id', 'approved_by'] as $fk) {
                $table->dropConstrainedForeignId($fk);
            }
            $table->dropColumn([
                'pickup_time_slot_id', 'request_type', 'waste_description', 'estimated_quantity', 'quantity_unit', 'approved_at',
                'rejection_reason', 'scheduled_at', 'completed_at', 'cancelled_at', 'cancellation_reason', 'reschedule_count',
            ]);
        });

        Schema::dropIfExists('recurring_pickup_schedules');
        Schema::dropIfExists('pickup_time_slots');
    }
};
