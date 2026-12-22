<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Reshapes `addresses` for Bangladesh's administrative hierarchy
 * (division > district > upazila > area). The table had no rows when this was
 * written; the old free-form columns are replaced, not migrated.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('addresses', function (Blueprint $table) {
            $table->dropIndex(['city']);
            $table->dropColumn(['label', 'line1', 'line2', 'city', 'state', 'country_code']);
        });

        Schema::table('addresses', function (Blueprint $table) {
            $table->string('address_type', 20)->default('home')->after('user_id');
            $table->string('division', 50)->after('address_type');
            $table->string('district', 60)->after('division');
            $table->string('upazila', 60)->nullable()->after('district');
            $table->string('area', 100)->nullable()->after('upazila');
            $table->string('street_address')->after('area');
            $table->softDeletes();

            $table->index(['division', 'district']);
        });
    }

    public function down(): void
    {
        Schema::table('addresses', function (Blueprint $table) {
            $table->dropIndex(['division', 'district']);
            $table->dropSoftDeletes();
            $table->dropColumn(['address_type', 'division', 'district', 'upazila', 'area', 'street_address']);
        });

        Schema::table('addresses', function (Blueprint $table) {
            $table->string('label', 50)->nullable()->after('user_id');
            $table->string('line1')->default('')->after('label');
            $table->string('line2')->nullable()->after('line1');
            $table->string('city', 100)->default('')->index()->after('line2');
            $table->string('state', 100)->nullable()->after('city');
            $table->char('country_code', 2)->default('BD')->after('postal_code');
        });
    }
};
