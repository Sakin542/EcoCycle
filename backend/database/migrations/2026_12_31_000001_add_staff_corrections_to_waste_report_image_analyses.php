<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Staff can correct the AI's category for a report's photos. The model's own answer is
 * kept; the correction sits beside it and is used when exporting training data.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('waste_report_image_analyses', function (Blueprint $table) {
            $table->string('corrected_category', 40)->nullable()->after('detections');
            $table->foreignId('corrected_by')->nullable()->after('corrected_category')->constrained('users')->nullOnDelete();
            $table->dateTime('corrected_at')->nullable()->after('corrected_by');
            $table->string('correction_note', 255)->nullable()->after('corrected_at');

            $table->index('corrected_category');
        });
    }

    public function down(): void
    {
        Schema::table('waste_report_image_analyses', function (Blueprint $table) {
            $table->dropIndex(['corrected_category']);
            $table->dropConstrainedForeignId('corrected_by');
            $table->dropColumn(['corrected_category', 'corrected_at', 'correction_note']);
        });
    }
};
