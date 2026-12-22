<?php

namespace App\Http\Requests\WasteCategory;

use App\Enums\WasteUnit;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StoreWasteCategoryRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true; // Route middleware checks waste-categories.manage.
    }

    public function rules(): array
    {
        return [
            // Unique across deleted rows too: the database index includes them.
            'name' => ['required', 'string', 'min:2', 'max:100', Rule::unique('waste_categories', 'name')],
            'description' => ['nullable', 'string', 'max:1000'],
            'icon' => ['sometimes', 'nullable', 'string', 'max:50', 'regex:/^[a-z0-9-]+$/'],
            'unit' => ['required', Rule::enum(WasteUnit::class)],
            'is_recyclable' => ['sometimes', 'boolean'],
            'is_biodegradable' => ['sometimes', 'boolean'],
            'points_per_unit' => ['sometimes', 'numeric', 'min:0', 'max:10000'],
            'is_active' => ['sometimes', 'boolean'],
            'sort_order' => ['sometimes', 'integer', 'min:0', 'max:65535'],
        ];
    }
}
