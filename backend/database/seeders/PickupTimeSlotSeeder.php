<?php

namespace Database\Seeders;

use App\Models\PickupTimeSlot;
use Illuminate\Database\Seeder;

/**
 * Starting pickup windows (STEP 10): development examples, not promised operating hours.
 * Only creates missing slots, so admins' later changes are kept.
 */
class PickupTimeSlotSeeder extends Seeder
{
    public const SLOTS = [
        ['Morning', '08:00', '10:00'],
        ['Late morning', '10:00', '12:00'],
        ['Afternoon', '12:00', '14:00'],
        ['Late afternoon', '14:00', '16:00'],
        ['Evening', '16:00', '18:00'],
    ];

    public function run(): void
    {
        foreach (self::SLOTS as $i => [$name, $start, $end]) {
            PickupTimeSlot::firstOrCreate(['name' => $name], [
                'start_time' => $start,
                'end_time' => $end,
                'capacity' => 20,
                'operating_days' => [6, 7, 1, 2, 3, 4], // Saturday–Thursday; Friday off
                'service_districts' => null,
                'is_active' => true,
                'sort_order' => $i,
            ]);
        }
    }
}
