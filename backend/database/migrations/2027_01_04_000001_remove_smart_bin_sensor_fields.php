<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Removes the IoT sensor fields from smart bins: people enter fill levels (STEP 14), there
 * are no devices. smart_bins.last_sensor_update becomes last_reading_at (values kept);
 * smart_bin_readings.battery_level and temperature are dropped (their values are lost).
 * The "offline" status no longer exists: an offline bin becomes "full" at 100% or more,
 * otherwise "active" (not "inactive", which could not take readings).
 *
 * down() brings the three columns back empty (except last_sensor_update, copied back from
 * last_reading_at). Battery, temperature and which bins were offline cannot be restored.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('smart_bins', function (Blueprint $table) {
            $table->dateTime('last_reading_at')->nullable()->after('status')->comment('time of the latest reading in use');
        });

        DB::table('smart_bins')->update(['last_reading_at' => DB::raw('last_sensor_update')]);
        DB::table('smart_bins')->where('status', 'offline')->where('current_fill_percentage', '>=', 100)->update(['status' => 'full']);
        DB::table('smart_bins')->where('status', 'offline')->update(['status' => 'active']);

        Schema::table('smart_bins', function (Blueprint $table) {
            $table->dropColumn('last_sensor_update');
        });
        Schema::table('smart_bin_readings', function (Blueprint $table) {
            $table->dropColumn(['battery_level', 'temperature']);
        });
    }

    public function down(): void
    {
        Schema::table('smart_bin_readings', function (Blueprint $table) {
            $table->unsignedTinyInteger('battery_level')->nullable()->after('fill_percentage');
            $table->decimal('temperature', 5, 2)->nullable()->after('battery_level')->comment('degrees C');
        });
        Schema::table('smart_bins', function (Blueprint $table) {
            $table->dateTime('last_sensor_update')->nullable()->after('status');
        });

        DB::table('smart_bins')->update(['last_sensor_update' => DB::raw('last_reading_at')]);

        Schema::table('smart_bins', function (Blueprint $table) {
            $table->dropColumn('last_reading_at');
        });
    }
};
