<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * STEP 08b: what the vision models found in each report photo. One row per photo.
 * Suggestions only: staff decide the report's category.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('waste_report_image_analyses', function (Blueprint $table) {
            $table->id();
            $table->foreignId('waste_report_image_id')->unique()->constrained()->cascadeOnDelete();
            $table->string('status', 20)->default('pending');          // pending | completed | failed
            $table->string('predicted_category', 40)->nullable();       // waste category slug
            $table->decimal('confidence', 5, 4)->nullable();
            $table->json('top_predictions')->nullable();
            $table->json('detections')->nullable();                     // [{item, category, confidence, box}]
            $table->string('classifier_model', 60)->nullable();
            $table->string('detector_model', 60)->nullable();
            $table->string('error', 255)->nullable();
            $table->unsignedTinyInteger('attempts')->default(0);
            $table->dateTime('analysed_at')->nullable();
            $table->timestamps();

            $table->index('status');
            $table->index('predicted_category');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('waste_report_image_analyses');
    }
};
