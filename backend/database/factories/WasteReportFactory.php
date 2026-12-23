<?php

namespace Database\Factories;

use App\Enums\WasteReportPriority;
use App\Enums\WasteReportStatus;
use App\Enums\WasteReportType;
use App\Models\User;
use App\Models\WasteCategory;
use App\Models\WasteReport;
use Database\Factories\Support\BangladeshLocations;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/** @extends Factory<WasteReport> */
class WasteReportFactory extends Factory
{
    public function definition(): array
    {
        $place = BangladeshLocations::random();

        return [
            'reference_number' => 'WR-T-'.Str::upper(Str::random(10)),
            'user_id' => User::factory(),
            'address_id' => null,
            'waste_category_id' => WasteCategory::factory(),
            'title' => fake()->randomElement(['Overflowing street bin', 'Dumped construction waste', 'Plastic waste in drain', 'Uncollected household waste']),
            'description' => fake()->sentence(12),
            'report_type' => WasteReportType::General,
            'priority' => WasteReportPriority::Medium,
            'latitude' => $place['latitude'],
            'longitude' => $place['longitude'],
            'location_description' => null,
            'status' => WasteReportStatus::Submitted,
            'reported_at' => fake()->dateTimeBetween('-30 days'),
        ];
    }

    public function status(WasteReportStatus $status): static
    {
        return $this->state(fn () => ['status' => $status]);
    }

    public function illegalDumping(): static
    {
        return $this->state(fn () => ['report_type' => WasteReportType::IllegalDumping]);
    }
}
