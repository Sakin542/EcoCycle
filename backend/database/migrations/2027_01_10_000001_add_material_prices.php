<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * STEP 19 Part A: the daily material price list (BDT per kg) that pays waste bank deposits.
 * A price is for a category, optionally one item, optionally one center, and one grade (A, B, C).
 * NULL item / center = every item / every center. MySQL lets NULLs repeat in a unique key, so
 * "no two active prices overlap" is checked by MaterialPriceService in a locked transaction.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('material_prices', function (Blueprint $table) {
            $table->id();
            $table->foreignId('waste_category_id')->constrained()->restrictOnDelete();
            $table->foreignId('waste_item_id')->nullable()->constrained()->restrictOnDelete()->comment('NULL = every item of the category');
            $table->foreignId('recycling_center_id')->nullable()->constrained()->restrictOnDelete()->comment('NULL = every center');
            $table->string('grade', 1)->comment('A | B | C (never rejected)');
            $table->decimal('price_per_kg', 10, 2)->comment('BDT');
            $table->date('starts_on');
            $table->date('ends_on')->nullable()->comment('NULL = until a new price starts');
            $table->string('status', 12)->default('suggested')->comment('active | suggested | rejected | cancelled');
            $table->string('source', 12)->default('manual')->comment('manual | csv | suggestion | estimate | sample');
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('approved_by')->nullable()->constrained('users')->nullOnDelete();
            $table->dateTime('approved_at')->nullable();
            $table->foreignId('decided_by')->nullable()->constrained('users')->nullOnDelete()->comment('who rejected or cancelled it');
            $table->dateTime('decided_at')->nullable();
            $table->string('note', 255)->nullable();
            $table->timestamps();

            $table->index(['waste_category_id', 'grade', 'status', 'starts_on'], 'mp_cat_grade_status_start_index');
            $table->index(['status', 'starts_on'], 'mp_status_start_index');
            $table->index(['recycling_center_id', 'status'], 'mp_center_status_index');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('material_prices');
    }
};
