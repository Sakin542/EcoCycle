<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * STEP 20 Part A: verified recyclers and NGOs, marketplace listings (sell and buyer requests),
 * reports and moderation (shared by the whole marketplace and the reuse board), user blocks and
 * the automatic text check's word lists and results. No money moves through the app.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('organization_verifications', function (Blueprint $table) {
            $table->id();
            $table->foreignId('organization_id')->constrained('organizations', 'id', 'ov_org_fk')->cascadeOnDelete();
            $table->string('type', 10)->comment('recycler | ngo');
            $table->string('license_number', 80)->comment('license or registration number');
            $table->json('documents')->nullable()->comment('private file paths');
            $table->json('materials')->nullable()->comment('waste category ids (recyclers)');
            $table->string('service_area', 255)->nullable();
            $table->string('status', 10)->default('pending')->comment('pending | approved | rejected | expired | revoked');
            $table->foreignId('applied_by')->constrained('users', 'id', 'ov_applied_by_fk')->restrictOnDelete();
            $table->foreignId('reviewed_by')->nullable()->constrained('users', 'id', 'ov_reviewed_by_fk')->nullOnDelete();
            $table->dateTime('reviewed_at')->nullable();
            $table->string('reason', 255)->nullable();
            $table->date('expires_on')->nullable();
            $table->dateTime('expiry_warned_at')->nullable();
            $table->timestamps();

            $table->index(['organization_id', 'status'], 'ov_org_status_index');
            $table->index(['status', 'expires_on'], 'ov_status_expires_index');
        });

        Schema::create('marketplace_listings', function (Blueprint $table) {
            $table->id();
            $table->string('code', 20)->unique('ml_code_unique');
            $table->string('kind', 4)->comment('sell | buy (buyer request)');
            $table->foreignId('user_id')->constrained('users', 'id', 'ml_user_fk')->restrictOnDelete();
            $table->foreignId('organization_id')->nullable()->constrained('organizations', 'id', 'ml_org_fk')->nullOnDelete();
            $table->foreignId('recycling_center_id')->nullable()->constrained('recycling_centers', 'id', 'ml_center_fk')->nullOnDelete();
            $table->foreignId('waste_category_id')->constrained('waste_categories', 'id', 'ml_category_fk')->restrictOnDelete();
            $table->foreignId('waste_item_id')->nullable()->constrained('waste_items', 'id', 'ml_item_fk')->nullOnDelete();
            $table->string('expected_grade', 1)->nullable()->comment("seller's estimate A | B | C, not an official grade");
            $table->string('title', 120);
            $table->text('description')->nullable();
            $table->decimal('quantity_kg', 10, 2);
            $table->decimal('remaining_kg', 10, 2);
            $table->decimal('minimum_kg', 10, 2)->nullable();
            $table->decimal('price_per_kg', 10, 2)->nullable()->comment('BDT; NULL = open to offers');
            $table->boolean('negotiable')->default(true);
            $table->string('division', 40);
            $table->string('district', 40);
            $table->string('upazila', 60)->nullable();
            $table->string('area', 120)->nullable();
            $table->decimal('latitude', 10, 7)->nullable()->comment('private exact place');
            $table->decimal('longitude', 10, 7)->nullable();
            $table->date('available_until');
            $table->string('status', 10)->default('draft')->comment('draft | in_review | active | paused | sold_out | expired | removed');
            $table->dateTime('hidden_at')->nullable()->comment('hidden by reports until staff check it');
            $table->string('status_reason', 255)->nullable();
            $table->dateTime('published_at')->nullable();
            $table->unsignedSmallInteger('renewals')->default(0);
            $table->timestamps();

            $table->index(['kind', 'status', 'waste_category_id'], 'ml_kind_status_cat_index');
            $table->index(['user_id', 'status'], 'ml_user_status_index');
            $table->index(['status', 'available_until'], 'ml_status_until_index');
            $table->index(['district', 'status'], 'ml_district_status_index');
        });

        Schema::create('marketplace_listing_photos', function (Blueprint $table) {
            $table->id();
            $table->foreignId('marketplace_listing_id')->constrained('marketplace_listings', 'id', 'mlp_listing_fk')->cascadeOnDelete();
            $table->string('path', 255);
            $table->unsignedTinyInteger('position')->default(0);
            $table->string('phash', 16)->nullable()->comment('64-bit difference hash (hex), to find reused photos');
            $table->timestamps();

            $table->index('phash', 'mlp_phash_index');
        });

        // Reports and automatic flags on any marketplace or reuse thing.
        Schema::create('content_flags', function (Blueprint $table) {
            $table->id();
            $table->string('flaggable_type', 40)->comment('listing | reuse_post | message | review | user | offer | request');
            $table->unsignedBigInteger('flaggable_id');
            $table->foreignId('owner_id')->nullable()->constrained('users', 'id', 'cf_owner_fk')->nullOnDelete()->comment('who owns the reported thing');
            $table->string('source', 12)->comment('user | text_rules | photo_check | model');
            $table->string('reason', 20)->comment('unsafe | fake | asks_money | not_allowed | spam | offensive | other');
            $table->string('rule', 40)->nullable()->comment('the automatic rule that matched');
            $table->text('detail')->nullable();
            $table->decimal('score', 6, 3)->nullable();
            $table->foreignId('reported_by')->nullable()->constrained('users', 'id', 'cf_reported_by_fk')->nullOnDelete();
            $table->string('status', 10)->default('open')->comment('open | confirmed | dismissed');
            $table->foreignId('reviewed_by')->nullable()->constrained('users', 'id', 'cf_reviewed_by_fk')->nullOnDelete();
            $table->dateTime('reviewed_at')->nullable();
            $table->string('note', 255)->nullable();
            $table->timestamps();

            // One person reports the same thing once (automatic flags have no reporter).
            $table->unique(['flaggable_type', 'flaggable_id', 'reported_by'], 'cf_once_per_reporter_unique');
            $table->index(['status', 'created_at'], 'cf_status_created_index');
            $table->index(['source', 'rule', 'status'], 'cf_source_rule_status_index');
            $table->index(['owner_id', 'status'], 'cf_owner_status_index');
        });

        // What staff decided. Rows are never changed.
        Schema::create('moderation_actions', function (Blueprint $table) {
            $table->id();
            $table->string('target_type', 40);
            $table->unsignedBigInteger('target_id');
            $table->foreignId('target_user_id')->nullable()->constrained('users', 'id', 'ma_target_user_fk')->nullOnDelete();
            $table->string('action', 10)->comment('keep | hide | remove | warn | suspend');
            $table->string('reason', 255);
            $table->foreignId('by')->constrained('users', 'id', 'ma_by_fk')->restrictOnDelete();
            $table->dateTime('until')->nullable()->comment('end of a marketplace suspension');
            $table->timestamp('created_at')->nullable();

            $table->index(['target_type', 'target_id'], 'ma_target_index');
            $table->index(['target_user_id', 'action', 'until'], 'ma_user_action_until_index');
        });

        Schema::create('moderation_appeals', function (Blueprint $table) {
            $table->id();
            $table->foreignId('moderation_action_id')->unique('map_action_unique')->constrained('moderation_actions', 'id', 'map_action_fk')->cascadeOnDelete();
            $table->foreignId('user_id')->constrained('users', 'id', 'map_user_fk')->restrictOnDelete();
            $table->text('text');
            $table->string('result', 12)->nullable()->comment('upheld | overturned');
            $table->string('decision_note', 255)->nullable();
            $table->foreignId('decided_by')->nullable()->constrained('users', 'id', 'map_decided_by_fk')->nullOnDelete();
            $table->boolean('decided_by_same_staff')->default(false)->comment('only one staff member was available');
            $table->dateTime('decided_at')->nullable();
            $table->timestamps();

            $table->index(['result', 'created_at'], 'map_result_index');
        });

        Schema::create('user_blocks', function (Blueprint $table) {
            $table->id();
            $table->foreignId('blocker_id')->constrained('users', 'id', 'ub_blocker_fk')->cascadeOnDelete();
            $table->foreignId('blocked_id')->constrained('users', 'id', 'ub_blocked_fk')->cascadeOnDelete();
            $table->timestamp('created_at')->nullable();

            $table->unique(['blocker_id', 'blocked_id'], 'ub_pair_unique');
            $table->index('blocked_id', 'ub_blocked_index');
        });

        // The automatic text check's words (English, Bangla, Banglish). Admins add, switch off and test them.
        Schema::create('moderation_words', function (Blueprint $table) {
            $table->id();
            $table->string('term', 80);
            $table->string('language', 10)->comment('en | bn | banglish');
            $table->string('category', 12)->comment('payment | forbidden | offensive | contact | price');
            $table->unsignedTinyInteger('points')->default(2);
            $table->boolean('active')->default(true);
            $table->boolean('needs_review')->default(false)->comment('starter word: please check it');
            $table->foreignId('created_by')->nullable()->constrained('users', 'id', 'mw_created_by_fk')->nullOnDelete();
            $table->timestamps();

            $table->unique(['term', 'category'], 'mw_term_category_unique');
            $table->index(['category', 'active'], 'mw_category_active_index');
        });

        // One row per checked text: the decision and which rules matched (staff see it; users get a simple message).
        Schema::create('text_check_results', function (Blueprint $table) {
            $table->id();
            $table->string('checkable_type', 40);
            $table->unsignedBigInteger('checkable_id');
            $table->foreignId('user_id')->nullable()->constrained('users', 'id', 'tcr_user_fk')->nullOnDelete();
            $table->string('kind', 12)->comment('listing | reuse | offer | message | review | request | dispute');
            $table->char('text_hash', 40)->nullable()->comment('sha1 of the cleaned text: finds the same text again');
            $table->string('decision', 8)->comment('allow | review | block');
            $table->unsignedSmallInteger('points')->default(0);
            $table->json('rules')->nullable();
            $table->string('checker', 30)->comment('which TextModerator answered');
            $table->string('error', 255)->nullable()->comment('the check failed: sent to review');
            $table->timestamp('created_at')->nullable();

            $table->index(['checkable_type', 'checkable_id'], 'tcr_checkable_index');
            $table->index(['decision', 'created_at'], 'tcr_decision_index');
            $table->index(['user_id', 'text_hash'], 'tcr_user_hash_index');
            $table->index(['user_id', 'kind', 'created_at'], 'tcr_user_kind_index');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('text_check_results');
        Schema::dropIfExists('moderation_words');
        Schema::dropIfExists('user_blocks');
        Schema::dropIfExists('moderation_appeals');
        Schema::dropIfExists('moderation_actions');
        Schema::dropIfExists('content_flags');
        Schema::dropIfExists('marketplace_listing_photos');
        Schema::dropIfExists('marketplace_listings');
        Schema::dropIfExists('organization_verifications');
    }
};
