<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * STEP 19 Part C: payout requests. The app never sends money: staff pay cash at a center, or send
 * a mobile wallet / bank transfer by hand outside the app and record it here. A request holds the
 * amount (waste_banks.held_balance); only a paid request writes a ledger entry.
 * receiver_details is encrypted (Laravel `encrypted:array` cast) and never listed or logged.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('waste_bank_redemptions', function (Blueprint $table) {
            $table->id();
            $table->string('redemption_code', 20)->unique('wbr_code_unique');
            $table->foreignId('waste_bank_id')->constrained('waste_banks', 'id', 'wbr_bank_fk')->restrictOnDelete();
            $table->decimal('amount', 12, 2)->comment('BDT');
            $table->string('method', 20)->comment('cash_at_center | mobile_wallet | bank_transfer');
            $table->foreignId('recycling_center_id')->nullable()->constrained('recycling_centers', 'id', 'wbr_center_fk')->restrictOnDelete()->comment('cash only');
            $table->text('receiver_details')->nullable()->comment('encrypted; wallet or bank details');
            $table->string('receiver_masked', 60)->nullable();
            $table->string('status', 12)->comment('pending | approved | paid | rejected | cancelled | expired');
            $table->date('requested_on')->comment('Asia/Dhaka date, for the daily limit');
            $table->string('cash_code_hash', 255)->nullable();
            $table->dateTime('cash_code_expires_at')->nullable();
            $table->unsignedTinyInteger('cash_code_tries')->default(0);
            $table->dateTime('cash_code_locked_at')->nullable();
            $table->string('reference_number', 100)->nullable()->comment('wallet / bank transfer reference');
            $table->foreignId('approved_by')->nullable()->constrained('users', 'id', 'wbr_approved_by_fk')->nullOnDelete();
            $table->dateTime('approved_at')->nullable();
            $table->foreignId('paid_by')->nullable()->constrained('users', 'id', 'wbr_paid_by_fk')->nullOnDelete();
            $table->dateTime('paid_at')->nullable();
            $table->foreignId('decided_by')->nullable()->constrained('users', 'id', 'wbr_decided_by_fk')->nullOnDelete()->comment('who rejected or cancelled');
            $table->dateTime('decided_at')->nullable();
            $table->string('reason', 255)->nullable();
            $table->string('client_key', 64)->nullable()->unique('wbr_client_key_unique');
            $table->foreignId('waste_bank_transaction_id')->nullable()->unique('wbr_transaction_unique')->constrained('waste_bank_transactions', 'id', 'wbr_transaction_fk')->restrictOnDelete();
            $table->timestamps();

            $table->index(['waste_bank_id', 'status'], 'wbr_bank_status_index');
            $table->index(['waste_bank_id', 'requested_on'], 'wbr_bank_day_index');
            $table->index(['status', 'approved_at'], 'wbr_status_approved_index');
            $table->index(['recycling_center_id', 'status'], 'wbr_center_status_index');
        });

        // Every status change; rows are never changed or deleted.
        Schema::create('waste_bank_redemption_histories', function (Blueprint $table) {
            $table->id();
            $table->foreignId('waste_bank_redemption_id')->constrained('waste_bank_redemptions', 'id', 'wbrh_redemption_fk')->restrictOnDelete();
            $table->string('old_status', 12)->nullable();
            $table->string('new_status', 12);
            $table->foreignId('changed_by')->nullable()->constrained('users', 'id', 'wbrh_changed_by_fk')->nullOnDelete();
            $table->string('note', 255)->nullable();
            $table->timestamp('created_at')->nullable();

            $table->index(['waste_bank_redemption_id', 'id'], 'wbrh_redemption_index');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('waste_bank_redemption_histories');
        Schema::dropIfExists('waste_bank_redemptions');
    }
};
