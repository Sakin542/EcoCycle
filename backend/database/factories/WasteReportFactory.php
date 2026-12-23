<?php

namespace Database\Factories;

use App\Enums\ReportVerificationStatus;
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

    /** Sets the operational status and the verification status that goes with it (STEP 09). */
    public function status(WasteReportStatus $status): static
    {
        $verification = match ($status) {
            WasteReportStatus::Submitted => ReportVerificationStatus::Pending,
            WasteReportStatus::UnderReview => ReportVerificationStatus::UnderReview,
            WasteReportStatus::Rejected => ReportVerificationStatus::Rejected,
            default => ReportVerificationStatus::Approved,
        };

        return $this->state(fn () => ['status' => $status, 'verification_status' => $verification]);
    }

    /** An approved report, ready for a cleanup assignment. */
    public function approved(): static
    {
        return $this->status(WasteReportStatus::Verified)->state(fn () => ['verified_at' => now()]);
    }

    public function illegalDumping(): static
    {
        return $this->state(fn () => ['report_type' => WasteReportType::IllegalDumping]);
    }
}
