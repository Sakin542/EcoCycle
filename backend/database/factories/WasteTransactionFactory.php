<?php

namespace Database\Factories;

use App\Enums\WasteTransactionType;
use App\Enums\WasteUnit;
use App\Models\User;
use App\Models\WasteCategory;
use App\Models\WasteTransaction;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<WasteTransaction> */
class WasteTransactionFactory extends Factory
{
    public function definition(): array
    {
        return [
            'user_id' => User::factory(),
            'waste_category_id' => WasteCategory::factory(),
            'waste_item_id' => null,
            'collection_id' => null,
            'quantity' => fake()->randomFloat(2, 0.5, 25),
            'unit' => WasteUnit::Kilogram,
            'transaction_type' => WasteTransactionType::Collection,
            'transaction_date' => fake()->dateTimeBetween('-60 days'),
            'notes' => null,
        ];
    }
}
