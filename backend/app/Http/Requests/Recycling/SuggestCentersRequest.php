<?php

namespace App\Http\Requests\Recycling;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/** POST /recycling/center-suggestions (STEP 18). The phone position is used for this request only. */
class SuggestCentersRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        [$south, $west, $north, $east] = config('ecocycle.routes.bangladesh_bounds');
        $max = (int) config('ecocycle.recycling.max_items');

        return [
            'address_id' => ['nullable', 'integer', 'min:1'],
            'latitude' => ['nullable', 'required_with:longitude', 'numeric', "between:{$south},{$north}"],
            'longitude' => ['nullable', 'required_with:latitude', 'numeric', "between:{$west},{$east}"],
            'area' => ['nullable', 'string', 'max:100'],
            'radius_km' => ['nullable', 'numeric', 'min:1', 'max:'.(int) config('ecocycle.recycling_centers.max_search_radius_km')],
            'planned_date' => ['required', 'date_format:Y-m-d'],
            'items' => ['required', 'array', 'min:1', "max:{$max}"],
            'items.*.waste_category_id' => ['required', 'integer', 'min:1'],
            'items.*.waste_item_id' => ['nullable', 'integer', 'min:1'],
            'items.*.estimated_quantity' => ['nullable', 'numeric', 'gt:0', 'max:100000'],
            'items.*.estimated_unit' => ['nullable', Rule::in(['kg', 'item', 'liter'])],
        ];
    }
}
