<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * STEP 18: recycling management, on top of the Step 17 centers and records.
 *
 * - recycling_submissions: a resident's drop-off or pickup of sorted recyclables to one center.
 *   A pickup links to ONE normal collection request (UNIQUE), never a second pickup system.
 * - recycling_submission_items: 1–10 materials. The resident's estimate stays; the center enters
 *   received / accepted / rejected kg and the final grade (A, B, C, rejected). original_* keeps
 *   what the resident entered when staff change a material.
 * - recycling_item_photos (private disk) and their AI photo analyses (a hint only).
 * - recycling_submission_histories: every status change, never edited.
 * - material_grading_guides: what A, B, C and rejected mean for a category or one item.
 * - recycling_transactions / waste_transactions: recycling_submission_item_id (UNIQUE): one
 *   processing record and one ledger row per item, never two.
 * Weights are DECIMAL kg.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('recycling_submissions', function (Blueprint $table) {
            $table->id();
            $table->string('submission_code', 20)->unique();
            $table->foreignId('user_id')->constrained()->restrictOnDelete();
            $table->foreignId('recycling_center_id')->constrained()->restrictOnDelete();
            $table->string('method', 10)->comment('drop_off | pickup');
            $table->foreignId('collection_request_id')->nullable()->unique()->constrained()->restrictOnDelete();
            $table->foreignId('address_id')->nullable()->constrained()->nullOnDelete()->comment('pickup address');
            $table->foreignId('pickup_time_slot_id')->nullable()->constrained()->nullOnDelete();
            $table->date('planned_date');
            $table->string('status', 15)->default('draft')->comment('draft | submitted | accepted | received | completed | rejected | cancelled | expired');
            $table->text('notes')->nullable();
            $table->string('reason', 255)->nullable()->comment('why it was rejected, cancelled or expired');
            $table->dateTime('submitted_at')->nullable();
            $table->dateTime('accepted_at')->nullable();
            $table->foreignId('decided_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('received_by')->nullable()->constrained('users')->nullOnDelete();
            $table->dateTime('received_at')->nullable();
            $table->dateTime('completed_at')->nullable();
            $table->dateTime('cancelled_at')->nullable();
            $table->dateTime('expired_at')->nullable();
            $table->date('reminded_for')->nullable()->comment('drop-off reminder already sent for this date');
            $table->timestamps();

            $table->index(['user_id', 'status'], 'rs_user_status_index');
            $table->index(['recycling_center_id', 'status', 'planned_date'], 'rs_center_status_date_index');
            $table->index(['status', 'planned_date'], 'rs_status_date_index');
        });

        Schema::create('recycling_submission_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('recycling_submission_id')->constrained()->cascadeOnDelete();
            $table->unsignedTinyInteger('position')->default(0);
            $table->foreignId('waste_category_id')->constrained()->restrictOnDelete();
            $table->foreignId('waste_item_id')->nullable()->constrained()->nullOnDelete();
            $table->decimal('estimated_quantity', 10, 2)->nullable()->comment("resident's estimate, never a final weight");
            $table->string('estimated_unit', 10)->nullable()->comment('kg | item | liter');
            $table->foreignId('original_waste_category_id')->nullable()->constrained('waste_categories')->nullOnDelete()->comment('what the resident entered, when staff changed it');
            $table->foreignId('original_waste_item_id')->nullable()->constrained('waste_items')->nullOnDelete();
            $table->boolean('added_by_center')->default(false);
            $table->decimal('received_weight_kg', 10, 2)->nullable();
            $table->decimal('accepted_weight_kg', 10, 2)->nullable();
            $table->decimal('rejected_weight_kg', 10, 2)->nullable();
            $table->string('grade', 10)->nullable()->comment('A | B | C | rejected (set by center staff)');
            $table->string('grade_reason', 20)->nullable()->comment('dirty | wet | mixed | damaged | wrong_material | other');
            $table->string('grade_reason_text', 255)->nullable();
            $table->foreignId('graded_by')->nullable()->constrained('users')->nullOnDelete();
            $table->dateTime('graded_at')->nullable();
            $table->string('note', 500)->nullable();
            // AI grade suggestion at grading time (Part B): what was shown and whether staff agreed.
            $table->boolean('ai_suggestion_shown')->default(false);
            $table->boolean('ai_shown_before_choice')->default(false)->comment('staff saw the suggestion before choosing (left out of training exports)');
            $table->string('ai_suggested_grade', 2)->nullable();
            $table->decimal('ai_confidence', 5, 4)->nullable();
            $table->string('ai_model', 60)->nullable();
            $table->boolean('ai_agreed')->nullable();
            $table->timestamps();

            $table->index(['recycling_submission_id', 'position'], 'rsi_submission_index');
            $table->index(['waste_category_id', 'grade'], 'rsi_category_grade_index');
        });

        Schema::create('recycling_item_photos', function (Blueprint $table) {
            $table->id();
            $table->foreignId('recycling_submission_item_id')->constrained()->cascadeOnDelete();
            $table->string('taken_by', 10)->comment('resident | center');
            $table->string('path')->comment('private disk');
            $table->unsignedInteger('size_bytes');
            $table->foreignId('uploaded_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index(['recycling_submission_item_id', 'taken_by'], 'rip_item_index');
        });

        Schema::create('recycling_item_photo_analyses', function (Blueprint $table) {
            $table->id();
            $table->foreignId('recycling_item_photo_id')->unique()->constrained()->cascadeOnDelete();
            $table->string('status', 10)->default('pending')->comment('pending | completed | failed');
            $table->string('predicted_category', 40)->nullable();
            $table->decimal('confidence', 5, 4)->nullable();
            $table->json('top_predictions')->nullable();
            $table->json('detections')->nullable();
            $table->string('classifier_model', 60)->nullable();
            $table->string('check_result', 20)->nullable()->comment('ok | different_material | mixed | unclear');
            $table->string('check_message', 255)->nullable();
            $table->string('suggested_grade', 2)->nullable()->comment('A | B | C, only from a trained grading model');
            $table->decimal('grade_confidence', 5, 4)->nullable();
            $table->json('grade_probabilities')->nullable();
            $table->string('grader_model', 60)->nullable();
            $table->string('grade_note', 255)->nullable()->comment('why there is no grade (no model, unsupported material…)');
            $table->string('error', 255)->nullable();
            $table->unsignedTinyInteger('attempts')->default(0);
            $table->dateTime('analysed_at')->nullable();
            $table->timestamps();
        });

        Schema::create('recycling_submission_histories', function (Blueprint $table) {
            $table->id();
            $table->foreignId('recycling_submission_id')->constrained()->cascadeOnDelete();
            $table->string('old_status', 15)->nullable();
            $table->string('new_status', 15);
            $table->foreignId('changed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('note', 500)->nullable();
            $table->timestamp('created_at')->nullable();

            $table->index(['recycling_submission_id', 'created_at'], 'rsh_submission_index');
        });

        Schema::create('material_grading_guides', function (Blueprint $table) {
            $table->id();
            $table->foreignId('waste_category_id')->constrained()->cascadeOnDelete();
            $table->foreignId('waste_item_id')->nullable()->constrained()->cascadeOnDelete();
            $table->unsignedBigInteger('item_key')->default(0)->comment('= waste_item_id or 0 (for the UNIQUE key)');
            $table->string('grade', 10)->comment('A | B | C | rejected');
            $table->text('description');
            $table->string('example_photo_path')->nullable()->comment('private disk');
            $table->boolean('active')->default(true);
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->unique(['waste_category_id', 'item_key', 'grade'], 'mgg_unique');
        });

        Schema::table('recycling_transactions', function (Blueprint $table) {
            $table->foreignId('recycling_submission_item_id')->nullable()->unique()->after('collection_id')->constrained()->restrictOnDelete();
            $table->string('grade', 10)->nullable()->after('rejected_weight')->comment('final grade from the submission (A | B | C | rejected)');
        });

        Schema::table('waste_transactions', function (Blueprint $table) {
            $table->foreignId('recycling_submission_item_id')->nullable()->unique()->after('collection_id')->constrained()->restrictOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('waste_transactions', function (Blueprint $table) {
            $table->dropForeign(['recycling_submission_item_id']);
            $table->dropUnique(['recycling_submission_item_id']);
            $table->dropColumn('recycling_submission_item_id');
        });
        Schema::table('recycling_transactions', function (Blueprint $table) {
            $table->dropForeign(['recycling_submission_item_id']);
            $table->dropUnique(['recycling_submission_item_id']);
            $table->dropColumn(['recycling_submission_item_id', 'grade']);
        });
        Schema::dropIfExists('material_grading_guides');
        Schema::dropIfExists('recycling_submission_histories');
        Schema::dropIfExists('recycling_item_photo_analyses');
        Schema::dropIfExists('recycling_item_photos');
        Schema::dropIfExists('recycling_submission_items');
        Schema::dropIfExists('recycling_submissions');
    }
};
