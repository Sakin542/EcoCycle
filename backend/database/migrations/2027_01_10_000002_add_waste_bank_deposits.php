<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * STEP 19 Part B: deposits from completed recycling submissions, holds, freezing, reversals,
 * adjustments and the links that make every money and points change happen once.
 * Existing accounts and ledger rows keep their balances: only nullable columns are added, and
 * held_balance starts at 0 (no redemptions exist yet).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('waste_banks', function (Blueprint $table) {
            $table->string('account_code', 20)->nullable()->unique('wb_account_code_unique')->after('user_id');
            $table->decimal('held_balance', 12, 2)->default(0)->after('current_balance')->comment('open redemption requests');
            $table->string('frozen_reason', 255)->nullable()->after('status');
            $table->foreignId('frozen_by')->nullable()->after('frozen_reason')->constrained('users', 'id', 'wb_frozen_by_fk')->nullOnDelete();
            $table->dateTime('frozen_at')->nullable()->after('frozen_by');
        });
        // Account codes for existing accounts (shown on statements).
        DB::table('waste_banks')->whereNull('account_code')->orderBy('id')->each(function ($b) {
            DB::table('waste_banks')->where('id', $b->id)->update(['account_code' => 'WB-'.str_pad((string) $b->id, 6, '0', STR_PAD_LEFT)]);
        });

        Schema::table('waste_bank_transactions', function (Blueprint $table) {
            $table->string('reference_type', 30)->nullable()->after('collection_id')->comment('deposit | correction | redemption | adjustment');
            $table->unsignedBigInteger('reference_id')->nullable()->after('reference_type');
            $table->foreignId('reversed_transaction_id')->nullable()->after('reference_id')
                ->unique('wbt_reversed_unique')->constrained('waste_bank_transactions', 'id', 'wbt_reversed_fk')->restrictOnDelete();
            $table->foreignId('created_by')->nullable()->after('description')->constrained('users', 'id', 'wbt_created_by_fk')->nullOnDelete();
            $table->string('client_key', 64)->nullable()->unique('wbt_client_key_unique')->after('created_by');
            // One entry of each type per thing: one deposit entry per deposit, one withdrawal per redemption, ...
            $table->unique(['reference_type', 'reference_id', 'transaction_type'], 'wbt_reference_unique');
        });

        Schema::create('waste_bank_deposits', function (Blueprint $table) {
            $table->id();
            $table->string('deposit_code', 20)->unique('wbd_code_unique');
            $table->foreignId('waste_bank_id')->constrained('waste_banks', 'id', 'wbd_bank_fk')->restrictOnDelete();
            $table->foreignId('recycling_submission_id')->unique('wbd_submission_unique')->constrained('recycling_submissions', 'id', 'wbd_submission_fk')->restrictOnDelete();
            $table->foreignId('recycling_center_id')->constrained('recycling_centers', 'id', 'wbd_center_fk')->restrictOnDelete();
            $table->date('received_on')->comment('Asia/Dhaka date the center received it: the price date');
            $table->decimal('total_weight_kg', 10, 2)->default(0)->comment('accepted kg');
            $table->decimal('rejected_weight_kg', 10, 2)->default(0);
            $table->decimal('total_value', 12, 2)->default(0)->comment('BDT, sum of rounded lines');
            $table->unsignedInteger('points')->default(0);
            $table->string('status', 15)->comment('pending_price | pending_review | credited | rejected | reversed');
            $table->foreignId('waste_bank_transaction_id')->nullable()->unique('wbd_transaction_unique')->constrained('waste_bank_transactions', 'id', 'wbd_transaction_fk')->restrictOnDelete();
            $table->dateTime('credited_at')->nullable();
            $table->foreignId('reviewed_by')->nullable()->constrained('users', 'id', 'wbd_reviewed_by_fk')->nullOnDelete();
            $table->dateTime('reviewed_at')->nullable();
            $table->string('reason', 255)->nullable();
            $table->json('missing_prices')->nullable()->comment('materials without a price on received_on');
            $table->timestamps();

            $table->index(['status', 'received_on'], 'wbd_status_date_index');
            $table->index(['waste_bank_id', 'created_at'], 'wbd_bank_created_index');
        });

        Schema::create('waste_bank_deposit_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('waste_bank_deposit_id')->constrained('waste_bank_deposits', 'id', 'wbdi_deposit_fk')->cascadeOnDelete();
            $table->foreignId('recycling_submission_item_id')->unique('wbdi_item_unique')->constrained('recycling_submission_items', 'id', 'wbdi_item_fk')->restrictOnDelete();
            $table->foreignId('waste_category_id')->constrained('waste_categories', 'id', 'wbdi_category_fk')->restrictOnDelete();
            $table->foreignId('waste_item_id')->nullable()->constrained('waste_items', 'id', 'wbdi_waste_item_fk')->restrictOnDelete();
            $table->string('grade', 10)->comment('final grade chosen by staff');
            $table->decimal('accepted_weight_kg', 10, 2);
            $table->decimal('rejected_weight_kg', 10, 2)->default(0);
            $table->string('rejected_reason', 255)->nullable();
            $table->decimal('price_per_kg', 10, 2)->nullable()->comment('copy of the price used');
            $table->foreignId('material_price_id')->nullable()->constrained('material_prices', 'id', 'wbdi_price_fk')->restrictOnDelete();
            $table->decimal('value', 12, 2)->nullable()->comment('accepted kg x price, rounded half up');
            $table->decimal('points_basis', 12, 4)->default(0)->comment('kg x points per kg x grade factor, before rounding down');
            $table->timestamps();

            $table->index('material_price_id', 'wbdi_price_index');
        });

        // Step 18 corrections after a deposit: one row per correction, ONE ledger entry each.
        Schema::create('waste_bank_corrections', function (Blueprint $table) {
            $table->id();
            $table->foreignId('waste_bank_deposit_id')->constrained('waste_bank_deposits', 'id', 'wbc_deposit_fk')->restrictOnDelete();
            $table->foreignId('recycling_submission_item_id')->constrained('recycling_submission_items', 'id', 'wbc_item_fk')->restrictOnDelete();
            $table->json('before')->comment('kg, grade, value and points of the line before');
            $table->json('after');
            $table->decimal('value_change', 12, 2)->comment('BDT, negative = taken back');
            $table->integer('points_change');
            $table->string('status', 15)->comment('applied | waiting | dismissed');
            $table->string('reason', 255)->comment('the admin reason for the Step 18 correction');
            $table->foreignId('corrected_by')->nullable()->constrained('users', 'id', 'wbc_corrected_by_fk')->nullOnDelete();
            $table->foreignId('waste_bank_transaction_id')->nullable()->unique('wbc_transaction_unique')->constrained('waste_bank_transactions', 'id', 'wbc_transaction_fk')->restrictOnDelete();
            $table->foreignId('reward_id')->nullable()->unique('wbc_reward_unique')->constrained('rewards', 'id', 'wbc_reward_fk')->restrictOnDelete();
            $table->foreignId('decided_by')->nullable()->constrained('users', 'id', 'wbc_decided_by_fk')->nullOnDelete();
            $table->dateTime('decided_at')->nullable();
            $table->string('decision_note', 255)->nullable();
            $table->timestamps();

            $table->index(['status', 'created_at'], 'wbc_status_created_index');
        });

        // Admin credits, debits and reversals. Above the limit a second admin approves.
        Schema::create('waste_bank_adjustments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('waste_bank_id')->constrained('waste_banks', 'id', 'wba_bank_fk')->restrictOnDelete();
            $table->string('kind', 10)->comment('credit | debit | reversal');
            $table->decimal('amount', 12, 2);
            $table->foreignId('target_transaction_id')->nullable()->constrained('waste_bank_transactions', 'id', 'wba_target_fk')->restrictOnDelete()->comment('the entry a reversal undoes');
            $table->string('reason', 255);
            $table->string('status', 10)->comment('pending | applied | rejected');
            $table->foreignId('requested_by')->constrained('users', 'id', 'wba_requested_by_fk')->restrictOnDelete();
            $table->foreignId('decided_by')->nullable()->constrained('users', 'id', 'wba_decided_by_fk')->nullOnDelete();
            $table->dateTime('decided_at')->nullable();
            $table->string('decision_note', 255)->nullable();
            $table->foreignId('waste_bank_transaction_id')->nullable()->unique('wba_transaction_unique')->constrained('waste_bank_transactions', 'id', 'wba_transaction_fk')->restrictOnDelete();
            $table->timestamps();

            $table->index(['status', 'created_at'], 'wba_status_created_index');
        });

        // Points once per deposit and type (the recycling award, and its reversal).
        Schema::table('rewards', function (Blueprint $table) {
            $table->foreignId('waste_bank_deposit_id')->nullable()->after('collection_id')->constrained('waste_bank_deposits', 'id', 'rewards_deposit_fk')->restrictOnDelete();
            $table->unique(['waste_bank_deposit_id', 'reward_type'], 'rewards_deposit_type_unique');
        });
    }

    public function down(): void
    {
        Schema::table('rewards', function (Blueprint $table) {
            $table->dropForeign('rewards_deposit_fk');
            $table->dropUnique('rewards_deposit_type_unique');
            $table->dropColumn('waste_bank_deposit_id');
        });
        Schema::dropIfExists('waste_bank_adjustments');
        Schema::dropIfExists('waste_bank_corrections');
        Schema::dropIfExists('waste_bank_deposit_items');
        Schema::dropIfExists('waste_bank_deposits');
        Schema::table('waste_bank_transactions', function (Blueprint $table) {
            $table->dropUnique('wbt_reference_unique');
            $table->dropForeign('wbt_reversed_fk');
            $table->dropForeign('wbt_created_by_fk');
            $table->dropUnique('wbt_reversed_unique');
            $table->dropUnique('wbt_client_key_unique');
            $table->dropColumn(['reference_type', 'reference_id', 'reversed_transaction_id', 'created_by', 'client_key']);
        });
        Schema::table('waste_banks', function (Blueprint $table) {
            $table->dropForeign('wb_frozen_by_fk');
            $table->dropUnique('wb_account_code_unique');
            $table->dropColumn(['account_code', 'held_balance', 'frozen_reason', 'frozen_by', 'frozen_at']);
        });
    }
};
