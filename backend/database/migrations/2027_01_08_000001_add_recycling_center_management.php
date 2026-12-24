<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * STEP 17: recycling center management, on the existing recycling_centers and
 * recycling_transactions tables (no second center or record system).
 *
 * - recycling_centers: code, details, license, its OWN location (copied from address_id, which
 *   stays as a legacy link), operating status, storage capacity, verification and changes that
 *   wait for an admin. `status` (active / inactive account) and processing_capacity (kg a day)
 *   stay. Existing centers become verified, so they stay visible.
 * - recycling_transactions: collection_id was already nullable (waste can arrive without an
 *   EcoCycle pickup); adds source, supplier note, who received it, a loss note and admin
 *   corrections. UNIQUE collection_id: a pickup is received once (NULLs allowed many times).
 * - New: materials, weekly hours, special dates, reviews, review reports and the processing
 *   log (history, never edited).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('recycling_centers', function (Blueprint $table) {
            $table->string('center_code', 20)->nullable()->unique()->after('id');
            $table->text('description')->nullable()->after('name');
            $table->string('website', 255)->nullable()->after('email');
            $table->string('license_number', 80)->nullable()->after('registration_number');
            $table->date('license_expires_on')->nullable()->after('license_number');
            $table->string('license_file_path')->nullable()->after('license_expires_on')->comment('private disk');
            $table->date('license_warned_for')->nullable()->after('license_file_path')->comment('expiry date already warned about');
            $table->string('division', 60)->nullable()->after('address_id');
            $table->string('district', 60)->nullable()->after('division');
            $table->string('upazila', 60)->nullable()->after('district');
            $table->string('area', 120)->nullable()->after('upazila');
            $table->string('street_address', 255)->nullable()->after('area');
            $table->decimal('storage_capacity_kg', 12, 2)->nullable()->after('processing_capacity');
            $table->string('operating_status', 20)->default('open')->after('status')->comment('open | temporarily_closed | full | permanently_closed');
            $table->string('status_note', 255)->nullable()->after('operating_status');
            $table->date('reopens_on')->nullable()->after('status_note');
            $table->string('photo_path')->nullable()->after('reopens_on')->comment('private disk');
            $table->string('verification_status', 15)->default('pending')->after('photo_path')->comment('pending | verified | rejected');
            $table->dateTime('verified_at')->nullable()->after('verification_status');
            $table->foreignId('verified_by')->nullable()->after('verified_at')->constrained('users')->nullOnDelete();
            $table->string('rejection_reason', 255)->nullable()->after('verified_by');
            $table->json('pending_changes')->nullable()->after('rejection_reason')->comment('manager changes waiting for an admin');
            $table->dateTime('pending_changes_at')->nullable()->after('pending_changes');
            $table->foreignId('created_by')->nullable()->after('pending_changes_at')->constrained('users')->nullOnDelete();

            $table->index(['verification_status', 'status']);
            $table->index(['district', 'area']);
            $table->index('operating_status');
            $table->index('license_expires_on');
        });

        // Existing centers: verified (visible), a code, and their address copied onto the center.
        foreach (DB::table('recycling_centers')->orderBy('id')->get() as $c) {
            $address = $c->address_id ? DB::table('addresses')->where('id', $c->address_id)->first() : null;
            DB::table('recycling_centers')->where('id', $c->id)->update([
                'center_code' => sprintf('RC-%04d', $c->id),
                'verification_status' => 'verified',
                'verified_at' => $c->created_at ?? now(),
                'division' => $address?->division,
                'district' => $address?->district,
                'upazila' => $address?->upazila,
                'area' => $address?->area,
                'street_address' => $address?->street_address,
                'latitude' => $c->latitude ?? $address?->latitude,
                'longitude' => $c->longitude ?? $address?->longitude,
            ]);
        }

        Schema::table('recycling_transactions', function (Blueprint $table) {
            $table->string('source', 15)->default('collection')->after('collection_id')->comment('collection | direct | other');
            $table->string('supplier_note', 255)->nullable()->after('source')->comment('who brought it (not public)');
            $table->foreignId('received_by')->nullable()->after('supplier_note')->constrained('users')->nullOnDelete();
            $table->text('notes')->nullable()->after('transaction_date');
            $table->string('loss_note', 255)->nullable()->after('notes')->comment('why recycled + rejected < received');
            $table->dateTime('completed_at')->nullable()->after('loss_note');
            $table->dateTime('corrected_at')->nullable()->after('completed_at');
            $table->foreignId('corrected_by')->nullable()->after('corrected_at')->constrained('users')->nullOnDelete();
            $table->string('correction_reason', 255)->nullable()->after('corrected_by');

            $table->unique('collection_id');
            $table->index(['recycling_center_id', 'processing_status'], 'recycling_tx_center_status_index');
        });
        DB::table('recycling_transactions')->whereNull('collection_id')->update(['source' => 'other']);
        DB::table('recycling_transactions')->where('processing_status', 'completed')->whereNull('completed_at')->update(['completed_at' => DB::raw('transaction_date')]);

        Schema::create('recycling_center_materials', function (Blueprint $table) {
            $table->id();
            $table->foreignId('recycling_center_id')->constrained()->cascadeOnDelete();
            $table->foreignId('waste_category_id')->constrained()->restrictOnDelete();
            $table->foreignId('waste_item_id')->nullable()->constrained()->restrictOnDelete()->comment('NULL = the whole category');
            $table->unsignedBigInteger('item_key')->default(0)->comment('= waste_item_id or 0 (for the UNIQUE key)');
            $table->boolean('is_excluded')->default(false)->comment('an item excluded from an accepted category');
            $table->decimal('min_kg', 10, 2)->nullable()->comment('per delivery');
            $table->decimal('max_kg', 10, 2)->nullable()->comment('per delivery');
            $table->decimal('daily_limit_kg', 12, 2)->nullable();
            $table->string('condition_note', 255)->nullable()->comment('e.g. washed and dry');
            $table->boolean('active')->default(true);
            $table->string('approval_status', 10)->default('approved')->comment('approved | pending | rejected (hazardous, e-waste, medical)');
            $table->foreignId('approved_by')->nullable()->constrained('users')->nullOnDelete();
            $table->dateTime('approved_at')->nullable();
            $table->timestamps();

            $table->unique(['recycling_center_id', 'waste_category_id', 'item_key'], 'rc_materials_unique');
            $table->index(['waste_category_id', 'active', 'approval_status'], 'rc_materials_search');
        });

        Schema::create('recycling_center_hours', function (Blueprint $table) {
            $table->id();
            $table->foreignId('recycling_center_id')->constrained()->cascadeOnDelete();
            $table->unsignedTinyInteger('weekday')->comment('ISO: 1 = Monday … 7 = Sunday');
            $table->time('opens_at');
            $table->time('closes_at')->comment('earlier than opens_at = after midnight');
            $table->timestamps();

            $table->index(['recycling_center_id', 'weekday']);
        });

        Schema::create('recycling_center_special_hours', function (Blueprint $table) {
            $table->id();
            $table->foreignId('recycling_center_id')->constrained()->cascadeOnDelete();
            $table->date('date');
            $table->boolean('is_closed')->default(true);
            $table->time('opens_at')->nullable();
            $table->time('closes_at')->nullable();
            $table->string('reason', 255)->nullable();
            $table->timestamps();

            $table->unique(['recycling_center_id', 'date']);
        });

        Schema::create('recycling_center_reviews', function (Blueprint $table) {
            $table->id();
            $table->foreignId('recycling_center_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->foreignId('recycling_transaction_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('collection_id')->nullable()->constrained()->nullOnDelete();
            $table->unsignedTinyInteger('rating');
            $table->text('comment')->nullable();
            $table->string('status', 10)->default('published')->comment('published | hidden');
            $table->text('reply')->nullable();
            $table->foreignId('replied_by')->nullable()->constrained('users')->nullOnDelete();
            $table->dateTime('replied_at')->nullable();
            $table->string('hidden_reason', 255)->nullable();
            $table->foreignId('hidden_by')->nullable()->constrained('users')->nullOnDelete();
            $table->dateTime('hidden_at')->nullable();
            $table->timestamps();

            $table->unique(['recycling_center_id', 'user_id']);
            $table->index(['recycling_center_id', 'status']);
        });
        DB::statement('ALTER TABLE recycling_center_reviews ADD CONSTRAINT rc_reviews_rating_range CHECK (rating BETWEEN 1 AND 5)');

        Schema::create('recycling_center_review_reports', function (Blueprint $table) {
            $table->id();
            $table->foreignId('review_id')->constrained('recycling_center_reviews')->cascadeOnDelete();
            $table->foreignId('reported_by')->constrained('users')->cascadeOnDelete();
            $table->string('reason', 255);
            $table->string('status', 10)->default('open')->comment('open | dismissed | actioned');
            $table->timestamps();

            $table->unique(['review_id', 'reported_by']);
            $table->index('status');
        });

        Schema::create('recycling_processing_logs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('recycling_transaction_id')->constrained()->cascadeOnDelete();
            $table->string('old_status', 20)->nullable();
            $table->string('new_status', 20);
            $table->decimal('recycled_weight', 10, 2)->nullable();
            $table->decimal('rejected_weight', 10, 2)->nullable();
            $table->string('note', 500)->nullable();
            $table->foreignId('changed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('created_at')->nullable();

            $table->index(['recycling_transaction_id', 'created_at'], 'rc_logs_tx_index');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('recycling_processing_logs');
        Schema::dropIfExists('recycling_center_review_reports');
        Schema::dropIfExists('recycling_center_reviews');
        Schema::dropIfExists('recycling_center_special_hours');
        Schema::dropIfExists('recycling_center_hours');
        Schema::dropIfExists('recycling_center_materials');

        // MySQL may use the UNIQUE index for the collection_id foreign key: keep a plain one first.
        if (! Schema::hasIndex('recycling_transactions', 'recycling_transactions_collection_id_foreign')) {
            Schema::table('recycling_transactions', fn (Blueprint $table) => $table->index('collection_id', 'recycling_transactions_collection_id_foreign'));
        }
        Schema::table('recycling_transactions', function (Blueprint $table) {
            $table->dropIndex('recycling_tx_center_status_index');
            $table->dropUnique(['collection_id']);
            $table->dropConstrainedForeignId('corrected_by');
            $table->dropConstrainedForeignId('received_by');
            $table->dropColumn(['source', 'supplier_note', 'notes', 'loss_note', 'completed_at', 'corrected_at', 'correction_reason']);
        });

        Schema::table('recycling_centers', function (Blueprint $table) {
            $table->dropIndex(['verification_status', 'status']);
            $table->dropIndex(['district', 'area']);
            $table->dropIndex(['operating_status']);
            $table->dropIndex(['license_expires_on']);
            $table->dropUnique(['center_code']);
            $table->dropConstrainedForeignId('verified_by');
            $table->dropConstrainedForeignId('created_by');
            $table->dropColumn([
                'center_code', 'description', 'website', 'license_number', 'license_expires_on', 'license_file_path', 'license_warned_for',
                'division', 'district', 'upazila', 'area', 'street_address', 'storage_capacity_kg', 'operating_status', 'status_note',
                'reopens_on', 'photo_path', 'verification_status', 'verified_at', 'rejection_reason', 'pending_changes', 'pending_changes_at',
            ]);
        });
    }
};
