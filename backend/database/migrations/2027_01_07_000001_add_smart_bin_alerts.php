<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * STEP 16: smart bin alerts and bin collection tasks (no sensors; alerts come from people's
 * readings, overflow events, the "no recent update" rule and problem reports).
 *
 * - smart_bin_alerts: one row per alert. "Only one unresolved per bin and type" is the UNIQUE
 *   open_key ("bin:type", NULL once resolved). "Only one level alert (almost full, full,
 *   overflow) per bin" is the UNIQUE level_key (= bin id while unresolved).
 * - smart_bin_alert_deliveries: one row per message sent (user, dedupe key, channel; UNIQUE),
 *   so every alert reaches each person once.
 * - smart_bin_alert_preferences: in-app / email per alert type and user.
 * - smart_bin_collection_tasks: emptying jobs for bins. They are NOT collection_requests (those
 *   belong to residents). One active task per bin: UNIQUE active_bin_id.
 * - collection_route_stops: a stop can now be a bin task (stop_type "bin").
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('smart_bin_alerts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('smart_bin_id')->constrained()->cascadeOnDelete();
            $table->string('type', 20)->comment('almost_full | full | overflow | no_recent_update | damaged');
            $table->string('severity', 10)->comment('info | warning | critical');
            $table->string('status', 15)->default('open')->comment('open | acknowledged | resolved');
            $table->string('title', 160);
            $table->text('details')->nullable();
            $table->string('source_type', 40)->nullable()->comment('overflow_event | problem_report | reading');
            $table->unsignedBigInteger('source_id')->nullable();
            $table->string('open_key', 40)->nullable()->unique()->comment('"bin:type" while unresolved');
            $table->unsignedBigInteger('level_key')->nullable()->unique()->comment('= bin id while an unresolved level alert');
            $table->unsignedTinyInteger('level_at_open')->nullable();
            $table->dateTime('opened_at');
            $table->foreignId('acknowledged_by')->nullable()->constrained('users')->nullOnDelete();
            $table->dateTime('acknowledged_at')->nullable();
            $table->dateTime('resolved_at')->nullable();
            $table->foreignId('resolved_by')->nullable()->constrained('users')->nullOnDelete()->comment('NULL = resolved automatically');
            $table->string('resolution_note', 255)->nullable();
            $table->boolean('suppressed')->default(false)->comment('resolved by hand while the cause existed: not reopened until it ends');
            $table->timestamps();

            $table->index(['status', 'severity']);
            $table->index(['smart_bin_id', 'type', 'status']);
            $table->index(['type', 'status']);
            $table->index('opened_at');
        });

        Schema::create('smart_bin_alert_deliveries', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->foreignId('alert_id')->nullable()->constrained('smart_bin_alerts')->cascadeOnDelete();
            $table->string('kind', 30)->comment('opened | reminder | burst | summary | collector | resident');
            $table->string('channel', 10)->comment('in_app | email');
            $table->string('dedupe_key', 120);
            $table->timestamp('created_at')->nullable();

            $table->unique(['user_id', 'dedupe_key', 'channel']);
            $table->index(['alert_id', 'kind']);
        });

        Schema::create('smart_bin_alert_preferences', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('alert_type', 20);
            $table->boolean('in_app');
            $table->boolean('email');
            $table->timestamps();

            $table->unique(['user_id', 'alert_type']);
        });

        Schema::create('smart_bin_collection_tasks', function (Blueprint $table) {
            $table->id();
            $table->string('task_code', 30)->unique();
            $table->foreignId('smart_bin_id')->constrained()->cascadeOnDelete();
            $table->foreignId('alert_id')->nullable()->constrained('smart_bin_alerts')->nullOnDelete();
            $table->unsignedBigInteger('active_bin_id')->nullable()->unique()->comment('= smart_bin_id while the task is active');
            $table->string('reason', 255);
            $table->string('priority', 10)->comment('normal | high | urgent');
            $table->string('status', 15)->default('pending')->comment('pending | approved | planned | in_progress | completed | failed | cancelled');
            $table->boolean('created_automatically')->default(false);
            $table->dateTime('due_at');
            $table->date('planned_date')->nullable();
            $table->foreignId('pickup_time_slot_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('collector_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('vehicle_id')->nullable()->constrained()->nullOnDelete();
            $table->unsignedBigInteger('route_stop_id')->nullable()->comment('the route stop while on a route');
            $table->unsignedTinyInteger('level_before')->nullable();
            $table->decimal('estimated_load_kg', 8, 2)->nullable()->comment('estimate: litres × level × kg per litre');
            $table->dateTime('started_at')->nullable();
            $table->dateTime('completed_at')->nullable();
            $table->decimal('collected_weight', 8, 2)->nullable()->comment('kg, entered by the collector');
            $table->string('proof_photo_path')->nullable()->comment('private disk');
            $table->foreignId('reading_id')->nullable()->constrained('smart_bin_readings')->nullOnDelete()->comment('the "emptied" reading');
            $table->string('failure_reason', 255)->nullable();
            $table->dateTime('failed_at')->nullable();
            $table->dateTime('cancelled_at')->nullable();
            $table->string('cancellation_reason', 255)->nullable();
            $table->text('notes')->nullable();
            $table->foreignId('approved_by')->nullable()->constrained('users')->nullOnDelete();
            $table->dateTime('approved_at')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index(['status', 'due_at']);
            $table->index(['collector_id', 'status']);
            $table->index(['vehicle_id', 'planned_date']);
            $table->index('planned_date');
        });

        Schema::table('collection_route_stops', function (Blueprint $table) {
            $table->foreignId('smart_bin_id')->nullable()->after('collection_id')->constrained()->nullOnDelete();
            $table->foreignId('bin_task_id')->nullable()->after('smart_bin_id')->constrained('smart_bin_collection_tasks')->nullOnDelete();
            $table->unsignedBigInteger('active_bin_task_id')->nullable()->unique()->after('bin_task_id')->comment('= bin_task_id while the route is active');
        });
    }

    public function down(): void
    {
        Schema::table('collection_route_stops', function (Blueprint $table) {
            $table->dropUnique(['active_bin_task_id']);
            $table->dropConstrainedForeignId('bin_task_id');
            $table->dropConstrainedForeignId('smart_bin_id');
            $table->dropColumn('active_bin_task_id');
        });
        Schema::dropIfExists('smart_bin_collection_tasks');
        Schema::dropIfExists('smart_bin_alert_preferences');
        Schema::dropIfExists('smart_bin_alert_deliveries');
        Schema::dropIfExists('smart_bin_alerts');
    }
};
