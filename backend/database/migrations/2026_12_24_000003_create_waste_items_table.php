<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('waste_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('waste_category_id')->constrained()->restrictOnDelete();
            $table->string('name', 120);
            $table->text('description')->nullable();
            $table->string('unit', 10)->default('kg');
            $table->decimal('estimated_price', 10, 2)->default(0)->comment('BDT per unit');
            $table->boolean('is_recyclable')->default(true);
            $table->boolean('is_active')->default(true);
            $table->timestamps();
            $table->softDeletes();

            $table->unique(['waste_category_id', 'name']);
            $table->index(['is_active', 'waste_category_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('waste_items');
    }
};
