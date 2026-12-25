<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * STEP 19 Part D: monthly statements (PDF, private disk). One per account and month (Asia/Dhaka).
 * A statement is never changed once made: late corrections belong to the month they are made in.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('waste_bank_statements', function (Blueprint $table) {
            $table->id();
            $table->foreignId('waste_bank_id')->constrained('waste_banks', 'id', 'wbs_bank_fk')->restrictOnDelete();
            $table->char('month', 7)->comment('YYYY-MM, Asia/Dhaka');
            $table->string('path', 255)->nullable()->comment('private disk');
            $table->decimal('opening_balance', 12, 2)->default(0);
            $table->decimal('total_in', 12, 2)->default(0);
            $table->decimal('total_out', 12, 2)->default(0);
            $table->decimal('closing_balance', 12, 2)->default(0);
            $table->decimal('held_at_end', 12, 2)->default(0)->comment('open payout requests on the last day');
            $table->unsignedInteger('entries')->default(0);
            $table->integer('points')->default(0);
            $table->string('status', 10)->comment('ready | failed');
            $table->string('error', 255)->nullable();
            $table->timestamps();

            $table->unique(['waste_bank_id', 'month'], 'wbs_bank_month_unique');
            $table->index(['month', 'status'], 'wbs_month_status_index');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('waste_bank_statements');
    }
};
