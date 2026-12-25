<?php

namespace App\Http\Requests\WasteBank;

use Illuminate\Foundation\Http\FormRequest;

/**
 * A material price (STEP 19): POST /admin/material-prices, PUT /admin/material-prices/{price}
 * (only while it waits for approval) and POST /recycling-center/price-suggestions. Amounts are
 * decimal strings: MaterialPriceService parses them with bcmath, never as floats.
 */
class MaterialPriceRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        $update = $this->isMethod('PUT');

        return [
            'waste_category_id' => [$update ? 'prohibited' : 'required', 'integer', 'min:1'],
            'waste_item_id' => [$update ? 'prohibited' : 'nullable', 'integer', 'min:1'],
            'recycling_center_id' => [$update ? 'prohibited' : 'nullable', 'integer', 'min:1'],
            'grade' => [$update ? 'sometimes' : 'required', 'string', 'in:A,B,C'],
            'price_per_kg' => [$update ? 'sometimes' : 'required', 'string', 'regex:/^\d{1,8}(\.\d{1,2})?$/'],
            'starts_on' => [$update ? 'sometimes' : 'required', 'date_format:Y-m-d'],
            'note' => ['nullable', 'string', 'max:255'],
            'confirm' => ['sometimes', 'boolean'],
        ];
    }

    public function messages(): array
    {
        return ['price_per_kg.regex' => 'Enter the price per kg in BDT as a number with at most 2 decimals, for example 32.50.'];
    }
}
