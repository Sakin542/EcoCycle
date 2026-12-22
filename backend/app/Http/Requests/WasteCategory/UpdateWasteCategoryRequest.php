<?php

namespace App\Http\Requests\WasteCategory;

use App\Enums\WasteUnit;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class UpdateWasteCategoryRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true; // Route middleware checks waste-categories.manage.
    }

    public function rules(): array
    {
        return [
            'name' => ['sometimes', 'required', 'string', 'min:2', 'max:100',
                Rule::unique('waste_categories', 'name')->ignore($this->route('waste_category'))],
            'description' => ['sometimes', 'nullable', 'string', 'max:1000'],
            'icon' => ['sometimes', 'nullable', 'string', 'max:50', 'regex:/^[a-z0-9-]+$/'],
            'unit' => ['sometimes', 'required', Rule::enum(WasteUnit::class)],
            'is_recyclable' => ['sometimes', 'boolean'],
            'is_biodegradable' => ['sometimes', 'boolean'],
            'points_per_unit' => ['sometimes', 'numeric', 'min:0', 'max:10000'],
            'is_active' => ['sometimes', 'boolean'],
            'sort_order' => ['sometimes', 'integer', 'min:0', 'max:65535'],
        ];
    }
}
