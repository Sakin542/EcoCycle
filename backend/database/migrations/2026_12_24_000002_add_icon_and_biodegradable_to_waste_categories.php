<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** The spec's `recyclable` and `status` already exist as is_recyclable and is_active. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('waste_categories', function (Blueprint $table) {
            $table->string('icon', 50)->nullable()->after('description');
            $table->boolean('is_biodegradable')->default(false)->after('is_recyclable')->index();
        });
    }

    public function down(): void
    {
        Schema::table('waste_categories', function (Blueprint $table) {
            $table->dropIndex(['is_biodegradable']);
            $table->dropColumn(['icon', 'is_biodegradable']);
        });
    }
};
