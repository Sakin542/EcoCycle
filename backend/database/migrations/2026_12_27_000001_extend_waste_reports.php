<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * STEP 08: waste reporting.
 *  - waste_reports gains a reference number, type, priority, location description,
 *    observed date, public-anonymity flag, assignee and workflow timestamps; the
 *    four-state status becomes the eight-state workflow (pending → submitted).
 *  - The single image_path becomes waste_report_images (many per report).
 *  - Status and priority changes are kept in their own history tables.
 * Existing reports are converted, not reset.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('waste_reports', function (Blueprint $table) {
            $table->string('reference_number', 20)->nullable()->unique()->after('id');
            $table->string('report_type', 30)->default('general')->after('description');
            $table->string('priority', 10)->default('medium')->after('report_type');
            $table->string('location_description', 255)->nullable()->after('longitude');
            $table->dateTime('observed_at')->nullable()->after('location_description');
            $table->boolean('is_anonymous_public')->default(false)->after('observed_at');
            $table->foreignId('assigned_to')->nullable()->after('status')->constrained('users')->nullOnDelete();
            $table->dateTime('assigned_at')->nullable()->after('assigned_to');
            $table->dateTime('verified_at')->nullable()->after('assigned_at');
            $table->dateTime('resolved_at')->nullable()->after('verified_at');
            $table->dateTime('closed_at')->nullable()->after('resolved_at');
        });

        Schema::create('waste_report_images', function (Blueprint $table) {
            $table->id();
            $table->foreignId('waste_report_id')->constrained()->cascadeOnDelete();
            $table->string('file_path');
            $table->string('original_filename', 255)->nullable();
            $table->string('mime_type', 50);
            $table->unsignedInteger('file_size');
            $table->unsignedSmallInteger('width')->nullable();
            $table->unsignedSmallInteger('height')->nullable();
            $table->dateTime('uploaded_at');
            $table->timestamps();

            $table->index(['waste_report_id', 'id']);
        });

        Schema::create('waste_report_status_histories', function (Blueprint $table) {
            $table->id();
            $table->foreignId('waste_report_id')->constrained()->cascadeOnDelete();
            $table->foreignId('changed_by')->nullable()->constrained('users')->nullOnDelete();
            // status = a status change; assignment = (re)assigned without a status change; note = internal note
            $table->string('event', 20)->default('status');
            $table->string('old_status', 20)->nullable();
            $table->string('new_status', 20);
            $table->text('change_reason')->nullable();   // shown to the reporter
            $table->text('internal_note')->nullable();   // staff only
            $table->timestamp('created_at')->useCurrent();

            $table->index(['waste_report_id', 'created_at']);
        });

        Schema::create('waste_report_priority_histories', function (Blueprint $table) {
            $table->id();
            $table->foreignId('waste_report_id')->constrained()->cascadeOnDelete();
            $table->foreignId('changed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('old_priority', 10)->nullable();
            $table->string('new_priority', 10);
            $table->text('reason')->nullable();
            $table->timestamp('created_at')->useCurrent();

            $table->index(['waste_report_id', 'created_at']);
        });

        // Existing reports: new status names, a reference number, their image and a first history row.
        DB::table('waste_reports')->where('status', 'pending')->update(['status' => 'submitted']);
        DB::table('waste_reports')->where('status', 'resolved')->whereNull('resolved_at')->update(['resolved_at' => DB::raw('updated_at')]);

        foreach (DB::table('waste_reports')->orderBy('id')->get() as $report) {
            DB::table('waste_reports')->where('id', $report->id)->update([
                'reference_number' => sprintf('WR-%s-%06d', date('Y', strtotime($report->reported_at)), $report->id),
            ]);

            if ($report->image_path) {
                DB::table('waste_report_images')->insert([
                    'waste_report_id' => $report->id,
                    'file_path' => $report->image_path,
                    'mime_type' => 'image/jpeg',
                    'file_size' => 0,
                    'uploaded_at' => $report->reported_at,
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
            }

            DB::table('waste_report_status_histories')->insert([
                'waste_report_id' => $report->id,
                'changed_by' => $report->user_id,
                'old_status' => null,
                'new_status' => 'submitted',
                'created_at' => $report->reported_at,
            ]);
            if ($report->status !== 'submitted') {
                DB::table('waste_report_status_histories')->insert([
                    'waste_report_id' => $report->id,
                    'changed_by' => null,
                    'old_status' => 'submitted',
                    'new_status' => $report->status,
                    'change_reason' => 'Status carried over from before STEP 08.',
                    'created_at' => $report->updated_at ?? now(),
                ]);
            }
            DB::table('waste_report_priority_histories')->insert([
                'waste_report_id' => $report->id,
                'changed_by' => $report->user_id,
                'old_priority' => null,
                'new_priority' => 'medium',
                'reason' => 'Default priority for a report made before STEP 08.',
                'created_at' => $report->reported_at,
            ]);
        }

        Schema::table('waste_reports', function (Blueprint $table) {
            $table->dropColumn('image_path');
            $table->index(['report_type', 'status']);
            $table->index(['priority', 'status']);
        });
    }

    public function down(): void
    {
        Schema::table('waste_reports', function (Blueprint $table) {
            $table->string('image_path')->nullable()->after('description');
        });

        foreach (DB::table('waste_report_images')->orderBy('id')->get() as $image) {
            DB::table('waste_reports')->where('id', $image->waste_report_id)->whereNull('image_path')->update(['image_path' => $image->file_path]);
        }

        DB::table('waste_reports')->where('status', 'submitted')->update(['status' => 'pending']);
        DB::table('waste_reports')->whereIn('status', ['verified', 'assigned', 'in_progress'])->update(['status' => 'under_review']);
        DB::table('waste_reports')->where('status', 'closed')->update(['status' => 'resolved']);

        Schema::dropIfExists('waste_report_priority_histories');
        Schema::dropIfExists('waste_report_status_histories');
        Schema::dropIfExists('waste_report_images');

        Schema::table('waste_reports', function (Blueprint $table) {
            $table->dropIndex(['report_type', 'status']);
            $table->dropIndex(['priority', 'status']);
            $table->dropConstrainedForeignId('assigned_to');
            $table->dropUnique(['reference_number']);
            $table->dropColumn([
                'reference_number', 'report_type', 'priority', 'location_description', 'observed_at',
                'is_anonymous_public', 'assigned_at', 'verified_at', 'resolved_at', 'closed_at',
            ]);
        });
    }
};
