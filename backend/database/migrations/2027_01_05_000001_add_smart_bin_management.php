<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * STEP 14: smart bin management, software only (people enter every value).
 *
 * smart_bins gets a name, type, its own location fields (never a resident's address), device
 * details, the latest emptied time, a photo and notes; capacity must be above 0 litres.
 * smart_bin_readings gets who recorded it, its source (manual | emptied) and a note; old rows
 * become "manual". Three new tables: overflow events, maintenance records and problem reports.
 *
 * "Only one" rules are UNIQUE keys that are set while something is open and NULL otherwise:
 *  - smart_bin_overflow_events.open_bin_id: one open overflow event per bin;
 *  - smart_bin_maintenance_records.active_bin_id: one job in progress per bin;
 *  - smart_bin_problem_reports.open_key ("bin:type"): one open report per bin and problem.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('smart_bins', function (Blueprint $table) {
            $table->string('name', 120)->nullable()->after('bin_code');
            $table->string('bin_type', 20)->default('street')->after('name');
            $table->string('division', 60)->nullable()->after('longitude');
            $table->string('district', 60)->nullable()->after('division');
            $table->string('upazila', 60)->nullable()->after('district');
            $table->string('area', 120)->nullable()->after('upazila');
            $table->string('location_note', 255)->nullable()->after('area')->comment('e.g. "by the mosque gate"');
            $table->string('manufacturer', 80)->nullable()->after('capacity');
            $table->string('model', 80)->nullable()->after('manufacturer');
            $table->string('serial_number', 80)->nullable()->unique()->after('model');
            $table->date('installed_at')->nullable()->after('serial_number');
            $table->dateTime('last_emptied_at')->nullable()->after('last_reading_at');
            $table->string('photo_path')->nullable()->after('last_emptied_at')->comment('private disk');
            $table->text('notes')->nullable()->after('photo_path');
            $table->foreignId('created_by')->nullable()->after('notes')->constrained('users')->nullOnDelete();

            $table->index('bin_type');
            $table->index(['district', 'area']);
            $table->index(['deleted_at', 'status']);
        });
        DB::statement('ALTER TABLE smart_bins ADD CONSTRAINT smart_bins_capacity_positive CHECK (capacity > 0)');

        Schema::table('smart_bin_readings', function (Blueprint $table) {
            $table->foreignId('recorded_by')->nullable()->after('recorded_at')->constrained('users')->nullOnDelete();
            $table->string('source', 10)->default('manual')->after('recorded_by');
            $table->string('note', 255)->nullable()->after('source');

            $table->index(['smart_bin_id', 'source']);
        });
        DB::table('smart_bin_readings')->whereNull('source')->update(['source' => 'manual']);

        Schema::create('smart_bin_overflow_events', function (Blueprint $table) {
            $table->id();
            $table->foreignId('smart_bin_id')->constrained()->cascadeOnDelete();
            $table->unsignedBigInteger('open_bin_id')->nullable()->unique()->comment('= smart_bin_id while open');
            $table->string('cause', 10)->comment('level | reported');
            $table->unsignedTinyInteger('highest_level');
            $table->dateTime('started_at');
            $table->dateTime('resolved_at')->nullable();
            $table->foreignId('reported_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('resolved_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('note', 255)->nullable();
            $table->timestamps();

            $table->index(['smart_bin_id', 'started_at']);
            $table->index('resolved_at');
        });

        Schema::create('smart_bin_problem_reports', function (Blueprint $table) {
            $table->id();
            $table->foreignId('smart_bin_id')->constrained()->cascadeOnDelete();
            $table->foreignId('reported_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('type', 15);
            $table->text('description')->nullable();
            $table->string('photo_path')->nullable()->comment('private disk');
            $table->string('status', 15)->default('open');
            $table->string('open_key', 40)->nullable()->unique()->comment('"bin:type" while open or in progress');
            $table->foreignId('resolved_by')->nullable()->constrained('users')->nullOnDelete();
            $table->dateTime('resolved_at')->nullable();
            $table->string('resolution_note', 255)->nullable();
            $table->timestamps();

            $table->index(['smart_bin_id', 'status']);
            $table->index(['status', 'created_at']);
        });

        Schema::create('smart_bin_maintenance_records', function (Blueprint $table) {
            $table->id();
            $table->foreignId('smart_bin_id')->constrained()->cascadeOnDelete();
            $table->foreignId('problem_report_id')->nullable()->constrained('smart_bin_problem_reports')->nullOnDelete();
            $table->unsignedBigInteger('active_bin_id')->nullable()->unique()->comment('= smart_bin_id while in progress');
            $table->string('type', 15);
            $table->string('status', 15)->default('scheduled');
            $table->date('scheduled_for')->nullable();
            $table->dateTime('started_at')->nullable();
            $table->dateTime('completed_at')->nullable();
            $table->dateTime('cancelled_at')->nullable();
            $table->foreignId('assigned_to')->nullable()->constrained('users')->nullOnDelete();
            $table->decimal('cost', 12, 2)->nullable()->comment('BDT');
            $table->text('notes')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index(['smart_bin_id', 'status']);
            $table->index(['status', 'scheduled_for']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('smart_bin_maintenance_records');
        Schema::dropIfExists('smart_bin_problem_reports');
        Schema::dropIfExists('smart_bin_overflow_events');

        Schema::table('smart_bin_readings', function (Blueprint $table) {
            $table->dropIndex(['smart_bin_id', 'source']);
            $table->dropConstrainedForeignId('recorded_by');
            $table->dropColumn(['source', 'note']);
        });

        DB::statement('ALTER TABLE smart_bins DROP CHECK smart_bins_capacity_positive');
        Schema::table('smart_bins', function (Blueprint $table) {
            $table->dropIndex(['bin_type']);
            $table->dropIndex(['district', 'area']);
            $table->dropIndex(['deleted_at', 'status']);
            $table->dropUnique(['serial_number']);
            $table->dropConstrainedForeignId('created_by');
            $table->dropColumn([
                'name', 'bin_type', 'division', 'district', 'upazila', 'area', 'location_note', 'manufacturer', 'model',
                'serial_number', 'installed_at', 'last_emptied_at', 'photo_path', 'notes',
            ]);
        });
    }
};
