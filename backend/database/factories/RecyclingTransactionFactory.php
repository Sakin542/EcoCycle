<?php

namespace Database\Factories;

use App\Enums\ProcessingStatus;
use App\Models\RecyclingCenter;
use App\Models\RecyclingTransaction;
use App\Models\WasteCategory;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<RecyclingTransaction> */
class RecyclingTransactionFactory extends Factory
{
    public function definition(): array
    {
        $received = fake()->randomFloat(2, 50, 800);
        $rejected = round($received * fake()->randomFloat(2, 0.02, 0.15), 2);

        return [
            'recycling_center_id' => RecyclingCenter::factory(),
            'collection_id' => null,
            'waste_category_id' => WasteCategory::factory(),
            'received_weight' => $received,
            'recycled_weight' => round($received - $rejected, 2),
            'rejected_weight' => $rejected,
            'processing_status' => ProcessingStatus::Completed,
            'transaction_date' => fake()->dateTimeBetween('-30 days'),
        ];
    }
}
