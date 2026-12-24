<?php

namespace App\Http\Requests\RecyclingCenter;

use Illuminate\Foundation\Http\FormRequest;

/** PUT …/materials: the whole list (categories, items, excluded items, limits). */
class MaterialsRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'materials' => ['present', 'array', 'max:200'],
            'materials.*.waste_category_id' => ['required', 'integer', 'exists:waste_categories,id'],
            'materials.*.waste_item_id' => ['nullable', 'integer', 'exists:waste_items,id'],
            'materials.*.is_excluded' => ['nullable', 'boolean'],
            'materials.*.min_kg' => ['nullable', 'numeric', 'min:0', 'max:100000'],
            'materials.*.max_kg' => ['nullable', 'numeric', 'min:0', 'max:100000'],
            'materials.*.daily_limit_kg' => ['nullable', 'numeric', 'min:0', 'max:10000000'],
            'materials.*.condition_note' => ['nullable', 'string', 'max:255'],
            'materials.*.active' => ['nullable', 'boolean'],
        ];
    }
}
