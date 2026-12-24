<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * STEP 15: bin monitoring (people and past readings only, no sensors).
 *
 * - smart_bins.update_limit_hours: optional per-bin "no recent update" limit (default in config).
 * - smart_bin_readings.client_key: a unique key the app sends with an update, so a retry after a
 *   network failure never saves the same reading twice.
 * - smart_bin_problem_reports: who it came from (staff | resident), how many residents reported
 *   it, and the review (confirmed | rejected, by whom, when, the level found).
 * - smart_bin_problem_reporters: each resident's report in a group (photo, note, where they
 *   were). One per resident and problem (UNIQUE).
 * - smart_bin_fill_estimates: the latest estimate per bin. NEVER a reading.
 * - smart_bin_estimate_checks: an estimate against the next real reading (accuracy).
 * - smart_bin_inspection_schedules / smart_bin_inspections: repeating inspections.
 *   open_schedule_id is set while an inspection is due and is UNIQUE: one due per schedule.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('smart_bins', function (Blueprint $table) {
            $table->unsignedSmallInteger('update_limit_hours')->nullable()->after('last_emptied_at')
                ->comment('"No recent update" after this many hours; NULL = config default');
        });

        Schema::table('smart_bin_readings', function (Blueprint $table) {
            $table->string('client_key', 64)->nullable()->unique()->after('note')->comment('retry key sent by the app');
        });

        Schema::table('smart_bin_problem_reports', function (Blueprint $table) {
            $table->string('source', 10)->default('staff')->after('reported_by')->comment('staff | resident');
            $table->unsignedInteger('reporter_count')->default(0)->after('source')->comment('residents in this group');
            $table->unsignedInteger('far_reporter_count')->default(0)->after('reporter_count')->comment('residents far from the bin');
            $table->string('review_result', 10)->nullable()->after('status')->comment('confirmed | rejected');
            $table->foreignId('reviewed_by')->nullable()->after('review_result')->constrained('users')->nullOnDelete();
            $table->dateTime('reviewed_at')->nullable()->after('reviewed_by');
            $table->string('review_note', 255)->nullable()->after('reviewed_at');
            $table->unsignedTinyInteger('confirmed_level')->nullable()->after('review_note');
            $table->foreignId('confirmed_reading_id')->nullable()->after('confirmed_level')->constrained('smart_bin_readings')->nullOnDelete();

            $table->index(['source', 'status', 'review_result']);
        });

        Schema::create('smart_bin_problem_reporters', function (Blueprint $table) {
            $table->id();
            $table->foreignId('problem_report_id')->constrained('smart_bin_problem_reports')->cascadeOnDelete();
            $table->foreignId('smart_bin_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('type', 15);
            $table->text('note')->nullable();
            $table->string('photo_path')->nullable()->comment('private disk, location data removed');
            $table->decimal('latitude', 10, 7)->nullable()->comment('the phone, only if shared');
            $table->decimal('longitude', 10, 7)->nullable();
            $table->unsignedInteger('distance_m')->nullable()->comment('from the bin');
            $table->boolean('far_from_bin')->default(false);
            $table->timestamps();

            $table->unique(['problem_report_id', 'user_id']);
            $table->index(['user_id', 'created_at']);
        });

        Schema::create('smart_bin_fill_estimates', function (Blueprint $table) {
            $table->id();
            $table->foreignId('smart_bin_id')->unique()->constrained()->cascadeOnDelete();
            $table->string('state', 20)->comment('estimated | not_enough_data | not_applicable');
            $table->string('reason', 255)->nullable();
            $table->unsignedTinyInteger('estimated_level')->nullable()->comment('as of calculated_at');
            $table->decimal('rate_per_hour', 8, 4)->nullable()->comment('percent per hour');
            $table->unsignedTinyInteger('based_on_level')->nullable()->comment('the last real level');
            $table->dateTime('based_on_reading_at')->nullable();
            $table->dateTime('almost_full_at')->nullable();
            $table->dateTime('full_at')->nullable();
            $table->string('confidence', 10)->nullable()->comment('low | medium | high');
            $table->string('confidence_reason', 255)->nullable();
            $table->unsignedSmallInteger('periods_used')->default(0);
            $table->unsignedSmallInteger('readings_used')->default(0);
            $table->string('method', 40);
            $table->dateTime('calculated_at');
            $table->timestamps();

            $table->index(['state', 'full_at']);
        });

        Schema::create('smart_bin_estimate_checks', function (Blueprint $table) {
            $table->id();
            $table->foreignId('smart_bin_id')->constrained()->cascadeOnDelete();
            $table->foreignId('reading_id')->unique()->constrained('smart_bin_readings')->cascadeOnDelete();
            $table->unsignedTinyInteger('estimated_level');
            $table->unsignedTinyInteger('actual_level');
            $table->smallInteger('error')->comment('actual − estimated, percentage points');
            $table->decimal('hours_ahead', 8, 2)->comment('hours from the last real reading');
            $table->string('confidence', 10)->nullable();
            $table->string('method', 40);
            $table->dateTime('estimate_calculated_at');
            $table->timestamp('created_at')->nullable();

            $table->index(['smart_bin_id', 'created_at']);
            $table->index('created_at');
        });

        Schema::create('smart_bin_inspection_schedules', function (Blueprint $table) {
            $table->id();
            $table->foreignId('smart_bin_id')->unique()->constrained()->cascadeOnDelete();
            $table->unsignedSmallInteger('every_days');
            $table->date('next_due_on');
            $table->foreignId('collector_id')->nullable()->constrained()->nullOnDelete();
            $table->boolean('active')->default(true);
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index(['active', 'next_due_on']);
        });

        Schema::create('smart_bin_inspections', function (Blueprint $table) {
            $table->id();
            $table->foreignId('smart_bin_id')->constrained()->cascadeOnDelete();
            $table->foreignId('schedule_id')->nullable()->constrained('smart_bin_inspection_schedules')->nullOnDelete();
            $table->unsignedBigInteger('open_schedule_id')->nullable()->unique()->comment('= schedule_id while due');
            $table->date('due_on');
            $table->string('status', 10)->default('due')->comment('due | completed | skipped');
            $table->dateTime('overdue_at')->nullable()->comment('marked by the daily command');
            $table->foreignId('inspected_by')->nullable()->constrained('users')->nullOnDelete();
            $table->dateTime('inspected_at')->nullable();
            $table->unsignedTinyInteger('fill_percentage')->nullable();
            $table->foreignId('reading_id')->nullable()->constrained('smart_bin_readings')->nullOnDelete();
            $table->json('checklist')->nullable()->comment('body, lid, lock, cleanliness, access, label: ok | problem');
            $table->string('result', 15)->nullable()->comment('good | needs_cleaning | needs_repair');
            $table->text('notes')->nullable();
            $table->string('photo_path')->nullable()->comment('private disk');
            $table->foreignId('problem_report_id')->nullable()->constrained('smart_bin_problem_reports')->nullOnDelete();
            $table->boolean('cleaning_suggested')->default(false);
            $table->foreignId('maintenance_record_id')->nullable()->constrained('smart_bin_maintenance_records')->nullOnDelete();
            $table->timestamps();

            $table->unique(['schedule_id', 'due_on']);
            $table->index(['status', 'due_on']);
            $table->index(['smart_bin_id', 'status']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('smart_bin_inspections');
        Schema::dropIfExists('smart_bin_inspection_schedules');
        Schema::dropIfExists('smart_bin_estimate_checks');
        Schema::dropIfExists('smart_bin_fill_estimates');
        Schema::dropIfExists('smart_bin_problem_reporters');

        Schema::table('smart_bin_problem_reports', function (Blueprint $table) {
            $table->dropIndex(['source', 'status', 'review_result']);
            $table->dropConstrainedForeignId('confirmed_reading_id');
            $table->dropConstrainedForeignId('reviewed_by');
            $table->dropColumn(['source', 'reporter_count', 'far_reporter_count', 'review_result', 'reviewed_at', 'review_note', 'confirmed_level']);
        });

        Schema::table('smart_bin_readings', function (Blueprint $table) {
            $table->dropUnique(['client_key']);
            $table->dropColumn('client_key');
        });

        Schema::table('smart_bins', function (Blueprint $table) {
            $table->dropColumn('update_limit_hours');
        });
    }
};
