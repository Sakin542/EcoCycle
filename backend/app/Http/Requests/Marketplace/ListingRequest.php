<?php

namespace App\Http\Requests\Marketplace;

use Illuminate\Foundation\Http\FormRequest;

/**
 * POST /marketplace/listings and PUT /marketplace/listings/{listing} (STEP 20). Kg and prices are
 * decimal strings; ListingService parses them with bcmath. The exact place comes from one of the
 * user's addresses (address_id) or a point, and never leaves the API.
 */
class ListingRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        $create = $this->isMethod('POST');
        $kg = ['string', 'regex:/^\d{1,6}(\.\d{1,2})?$/'];

        return [
            'kind' => [$create ? 'required' : 'prohibited', 'in:sell,buy'],
            'organization_id' => ['nullable', 'integer', 'min:1'],
            'recycling_center_id' => ['nullable', 'integer', 'min:1'],
            'waste_category_id' => [$create ? 'required' : 'sometimes', 'integer', 'min:1'],
            'waste_item_id' => ['nullable', 'integer', 'min:1'],
            'expected_grade' => ['nullable', 'in:A,B,C'],
            'title' => [$create ? 'required' : 'sometimes', 'string', 'min:4', 'max:120'],
            'description' => ['nullable', 'string', 'max:2000'],
            'quantity_kg' => [$create ? 'required' : 'sometimes', ...$kg],
            'minimum_kg' => ['nullable', ...$kg],
            'price_per_kg' => ['nullable', 'string', 'regex:/^\d{1,8}(\.\d{1,2})?$/'],
            'negotiable' => ['sometimes', 'boolean'],
            'address_id' => ['nullable', 'integer', 'min:1'],
            'division' => ['nullable', 'string', 'max:40'],
            'district' => ['nullable', 'string', 'max:40'],
            'upazila' => ['nullable', 'string', 'max:60'],
            'area' => ['nullable', 'string', 'max:120'],
            'latitude' => ['nullable', 'numeric', 'between:20,27'],
            'longitude' => ['nullable', 'numeric', 'between:88,93'],
            'available_until' => ['nullable', 'date_format:Y-m-d'],
            'publish' => ['sometimes', 'boolean'],
            'photos' => [$create ? 'sometimes' : 'prohibited', 'array', 'max:6'],
            'photos.*' => ['file', 'max:5120'],
        ];
    }

    public function messages(): array
    {
        return ['quantity_kg.regex' => 'Enter kg as a number with at most 2 decimals.', 'minimum_kg.regex' => 'Enter kg as a number with at most 2 decimals.',
            'price_per_kg.regex' => 'Enter the price per kg in BDT with at most 2 decimals.'];
    }
}
