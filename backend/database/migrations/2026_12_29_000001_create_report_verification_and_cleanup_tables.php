<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * STEP 09: waste report verification and cleanup assignment.
 *
 *  - waste_reports gains a verification status kept apart from the operational status,
 *    who verified it, notes, the rejection / more-evidence reasons, an evidence
 *    assessment and a link to the original report when it is a confirmed duplicate.
 *  - waste_report_verification_histories: every verification decision (append-only).
 *  - waste_report_duplicates: suggested and reviewed duplicate pairs.
 *  - cleanup_assignments, cleanup_evidences, cleanup_completion_reviews: the cleanup job,
 *    its before/after photos and the staff check of the finished work.
 *
 * History and evidence rows use RESTRICT foreign keys: they are never removed with a
 * report or user (both are soft deleted). Existing reports get a verification status
 * that matches how far they already are in the workflow.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('waste_reports', function (Blueprint $table) {
            $table->string('verification_status', 25)->default('pending')->after('status');
            $table->foreignId('verified_by')->nullable()->after('verified_at')->constrained('users')->nullOnDelete();
            $table->text('verification_notes')->nullable()->after('verified_by');      // staff only
            $table->text('rejection_reason')->nullable()->after('verification_notes'); // shown to the reporter
            $table->text('evidence_request_reason')->nullable()->after('rejection_reason'); // shown to the reporter
            $table->string('evidence_status', 15)->nullable()->after('evidence_request_reason');
            $table->foreignId('evidence_reviewed_by')->nullable()->after('evidence_status')->constrained('users')->nullOnDelete();
            $table->dateTime('evidence_reviewed_at')->nullable()->after('evidence_reviewed_by');
            $table->foreignId('duplicate_of_id')->nullable()->after('evidence_reviewed_at')->constrained('waste_reports')->nullOnDelete();

            $table->index(['verification_status', 'reported_at']);
        });

        DB::table('waste_reports')->whereIn('status', ['verified', 'assigned', 'in_progress', 'resolved', 'closed'])
            ->update(['verification_status' => 'approved']);
        DB::table('waste_reports')->where('status', 'rejected')->update(['verification_status' => 'rejected']);
        DB::table('waste_reports')->where('status', 'under_review')->update(['verification_status' => 'under_review']);

        Schema::create('waste_report_verification_histories', function (Blueprint $table) {
            $table->id();
            $table->foreignId('waste_report_id')->constrained()->restrictOnDelete();
            // The staff member who made the decision; NULL for the reporter's own evidence submissions.
            $table->foreignId('admin_id')->nullable()->constrained('users')->nullOnDelete();
            // decision | evidence_review | evidence_submitted | duplicate
            $table->string('event', 25)->default('decision');
            $table->string('old_verification_status', 25)->nullable();
            $table->string('new_verification_status', 25);
            $table->text('decision_reason')->nullable(); // may be shown to the reporter
            $table->text('internal_notes')->nullable();  // staff only
            $table->timestamp('created_at')->useCurrent();

            $table->index(['waste_report_id', 'created_at'], 'wr_verification_histories_report_created_index');
        });

        Schema::create('waste_report_duplicates', function (Blueprint $table) {
            $table->id();
            $table->foreignId('original_report_id')->constrained('waste_reports')->restrictOnDelete();
            $table->foreignId('duplicate_report_id')->constrained('waste_reports')->restrictOnDelete();
            $table->decimal('similarity_score', 5, 4)->nullable(); // 0..1
            $table->decimal('distance_meters', 10, 2)->nullable();
            $table->json('signals')->nullable(); // score breakdown: text, location, category, type
            $table->string('detection_method', 20);
            $table->string('review_status', 20)->default('pending');
            $table->foreignId('reviewed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->text('review_notes')->nullable();
            $table->dateTime('reviewed_at')->nullable();
            $table->timestamps();

            // One row per pair, whichever way round: (A, B) blocks (B, A).
            $table->unsignedBigInteger('pair_low')->storedAs('LEAST(original_report_id, duplicate_report_id)');
            $table->unsignedBigInteger('pair_high')->storedAs('GREATEST(original_report_id, duplicate_report_id)');
            $table->unique(['pair_low', 'pair_high']);
            $table->index(['duplicate_report_id', 'review_status']);
            $table->index('review_status');
        });
        // A report can never be its own duplicate.
        DB::statement('ALTER TABLE waste_report_duplicates ADD CONSTRAINT waste_report_duplicates_not_self CHECK (pair_low < pair_high)');

        Schema::create('cleanup_assignments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('waste_report_id')->constrained()->restrictOnDelete();
            // A user holding waste-reports.handle (Collection Agent). NULL while pending assignment.
            $table->foreignId('collector_id')->nullable()->constrained('users')->restrictOnDelete();
            $table->foreignId('vehicle_id')->nullable()->constrained()->restrictOnDelete();
            $table->foreignId('assigned_by')->constrained('users')->restrictOnDelete();
            $table->foreignId('reassigned_from_id')->nullable()->constrained('cleanup_assignments')->restrictOnDelete();
            $table->dateTime('assigned_at')->nullable();
            $table->dateTime('scheduled_at')->nullable();
            $table->dateTime('started_at')->nullable();
            $table->dateTime('completed_at')->nullable();
            $table->dateTime('cancelled_at')->nullable();
            $table->string('priority', 10)->default('medium');
            $table->text('instructions')->nullable();
            $table->string('status', 25)->default('pending_assignment');
            $table->text('completion_notes')->nullable();
            $table->text('cancellation_reason')->nullable();
            $table->timestamps();

            // At most one active (not cancelled / reassigned) job per report.
            $table->unsignedTinyInteger('active_slot')->nullable()
                ->storedAs("CASE WHEN status IN ('cancelled', 'reassigned') THEN NULL ELSE 1 END");
            $table->unique(['waste_report_id', 'active_slot']);
            $table->index(['collector_id', 'status']);
            $table->index(['status', 'scheduled_at']);
        });

        Schema::create('cleanup_evidences', function (Blueprint $table) {
            $table->id();
            $table->foreignId('cleanup_assignment_id')->constrained()->restrictOnDelete();
            $table->foreignId('uploaded_by')->constrained('users')->restrictOnDelete();
            $table->string('image_path');
            $table->string('image_type', 10); // before | after
            $table->string('description', 500)->nullable();
            $table->string('original_filename', 255)->nullable();
            $table->string('mime_type', 50);
            $table->unsignedInteger('file_size');
            $table->char('file_hash', 64); // SHA-256 of the stored original, to prove it was not altered
            $table->unsignedSmallInteger('width')->nullable();
            $table->unsignedSmallInteger('height')->nullable();
            $table->decimal('latitude', 10, 7)->nullable();
            $table->decimal('longitude', 10, 7)->nullable();
            $table->dateTime('captured_at')->nullable();
            $table->dateTime('uploaded_at');
            $table->foreignId('deleted_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->softDeletes(); // withdrawn photos are hidden, never erased

            $table->index(['cleanup_assignment_id', 'image_type']);
        });

        Schema::create('cleanup_completion_reviews', function (Blueprint $table) {
            $table->id();
            $table->foreignId('cleanup_assignment_id')->constrained()->restrictOnDelete();
            $table->foreignId('submitted_by')->nullable()->constrained('users')->nullOnDelete();
            $table->text('submission_notes')->nullable(); // the collector's completion notes for this round
            $table->dateTime('submitted_at');
            $table->foreignId('reviewed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('status', 30)->default('awaiting_review');
            $table->text('review_notes')->nullable();
            $table->dateTime('reviewed_at')->nullable();
            $table->timestamps();

            $table->index(['cleanup_assignment_id', 'status']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('cleanup_completion_reviews');
        Schema::dropIfExists('cleanup_evidences');
        Schema::dropIfExists('cleanup_assignments');
        Schema::dropIfExists('waste_report_duplicates');
        Schema::dropIfExists('waste_report_verification_histories');

        Schema::table('waste_reports', function (Blueprint $table) {
            $table->dropIndex(['verification_status', 'reported_at']);
            $table->dropConstrainedForeignId('duplicate_of_id');
            $table->dropConstrainedForeignId('evidence_reviewed_by');
            $table->dropConstrainedForeignId('verified_by');
            $table->dropColumn([
                'verification_status', 'verification_notes', 'rejection_reason',
                'evidence_request_reason', 'evidence_status', 'evidence_reviewed_at',
            ]);
        });
    }
};
