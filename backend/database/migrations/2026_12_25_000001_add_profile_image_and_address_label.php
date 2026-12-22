<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * STEP 06: profile images, optional address names, and a database-level
 * guarantee of at most one default address per user.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->string('profile_image_path')->nullable()->after('phone');
        });

        Schema::table('addresses', function (Blueprint $table) {
            // Optional name shown with the type, e.g. "Parents' house".
            $table->string('label', 50)->nullable()->after('address_type');

            // user_id for the live default address, NULL otherwise. MySQL has no
            // partial unique index, so this generated column carries the rule. It is
            // VIRTUAL: a STORED column may not use user_id, whose foreign key cascades.
            $table->unsignedBigInteger('default_owner_id')
                ->nullable()
                ->virtualAs('IF(`is_default` = 1 AND `deleted_at` IS NULL, `user_id`, NULL)');
            $table->unique('default_owner_id', 'addresses_one_default_per_user');
        });

        // Address types now follow the UI labels: Home, Office, School, Business, Other.
        DB::table('addresses')->where('address_type', 'work')->update(['address_type' => 'office']);
    }

    public function down(): void
    {
        DB::table('addresses')->whereIn('address_type', ['office', 'school'])->update(['address_type' => 'other']);

        Schema::table('addresses', function (Blueprint $table) {
            $table->dropUnique('addresses_one_default_per_user');
            $table->dropColumn(['default_owner_id', 'label']);
        });

        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn('profile_image_path');
        });
    }
};
