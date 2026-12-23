<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * STEP 07: richer waste categories and items.
 *  - Categories: yes/no booleans become graded values (recyclable: yes|conditional|
 *    specialized|no, biodegradable: yes|depends|no), is_active becomes status
 *    (active|inactive), plus image, recycling info, disposal guidance and safety notice.
 *  - Items: unique slug, image, optional price, status replaces is_active.
 * Existing values are carried over, not reset.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('waste_categories', function (Blueprint $table) {
            $table->string('image_path')->nullable()->after('icon');
            $table->string('recyclable', 20)->default('yes')->after('unit');
            $table->string('biodegradable', 20)->default('no')->after('recyclable');
            $table->text('recycling_info')->nullable()->after('biodegradable');
            $table->text('disposal_guidance')->nullable()->after('recycling_info');
            $table->text('safety_notice')->nullable()->after('disposal_guidance');
            $table->string('status', 20)->default('active')->after('points_per_unit');
        });

        DB::table('waste_categories')->update([
            'recyclable' => DB::raw("IF(is_recyclable = 1, 'yes', 'no')"),
            'biodegradable' => DB::raw("IF(is_biodegradable = 1, 'yes', 'no')"),
            'status' => DB::raw("IF(is_active = 1, 'active', 'inactive')"),
        ]);

        Schema::table('waste_categories', function (Blueprint $table) {
            $table->dropIndex(['is_recyclable']);
            $table->dropIndex(['is_biodegradable']);
            $table->dropIndex(['is_active']);
            $table->dropColumn(['is_recyclable', 'is_biodegradable', 'is_active']);

            $table->index(['status', 'sort_order']);
            $table->index('recyclable');
            $table->index('biodegradable');
        });

        Schema::table('waste_items', function (Blueprint $table) {
            $table->string('slug', 140)->nullable()->after('name');
            $table->string('image_path')->nullable()->after('description');
            $table->string('status', 20)->default('active')->after('is_recyclable');
        });

        // Unique slugs for existing items, from their names.
        $taken = [];
        foreach (DB::table('waste_items')->orderBy('id')->get(['id', 'name']) as $item) {
            $base = Str::slug($item->name) ?: 'item';
            $slug = $base;
            for ($i = 2; isset($taken[$slug]); $i++) {
                $slug = "{$base}-{$i}";
            }
            $taken[$slug] = true;
            DB::table('waste_items')->where('id', $item->id)->update(['slug' => $slug]);
        }
        DB::table('waste_items')->update(['status' => DB::raw("IF(is_active = 1, 'active', 'inactive')")]);

        Schema::table('waste_items', function (Blueprint $table) {
            $table->string('slug', 140)->nullable(false)->change();
            $table->unique('slug');
            $table->decimal('estimated_price', 10, 2)->nullable()->default(null)->change();

            $table->dropIndex(['is_active', 'waste_category_id']);
            $table->dropColumn('is_active');
            $table->index(['status', 'waste_category_id']);
        });
    }

    public function down(): void
    {
        Schema::table('waste_items', function (Blueprint $table) {
            $table->boolean('is_active')->default(true)->after('is_recyclable');
        });
        DB::table('waste_items')->update(['is_active' => DB::raw("status = 'active'")]);
        DB::table('waste_items')->whereNull('estimated_price')->update(['estimated_price' => 0]);
        Schema::table('waste_items', function (Blueprint $table) {
            $table->dropIndex(['status', 'waste_category_id']);
            $table->dropUnique(['slug']);
            $table->dropColumn(['slug', 'image_path', 'status']);
            $table->decimal('estimated_price', 10, 2)->default(0)->nullable(false)->change();
            $table->index(['is_active', 'waste_category_id']);
        });

        Schema::table('waste_categories', function (Blueprint $table) {
            $table->boolean('is_recyclable')->default(true)->after('unit');
            $table->boolean('is_biodegradable')->default(false)->after('is_recyclable');
            $table->boolean('is_active')->default(true)->after('points_per_unit');
        });
        DB::table('waste_categories')->update([
            'is_recyclable' => DB::raw("recyclable <> 'no'"),
            'is_biodegradable' => DB::raw("biodegradable = 'yes'"),
            'is_active' => DB::raw("status = 'active'"),
        ]);
        Schema::table('waste_categories', function (Blueprint $table) {
            $table->dropIndex(['status', 'sort_order']);
            $table->dropIndex(['recyclable']);
            $table->dropIndex(['biodegradable']);
            $table->dropColumn(['image_path', 'recyclable', 'biodegradable', 'recycling_info', 'disposal_guidance', 'safety_notice', 'status']);
            $table->index('is_recyclable');
            $table->index('is_biodegradable');
            $table->index('is_active');
        });
    }
};
