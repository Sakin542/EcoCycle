<?php

namespace App\Http\Requests\WasteCategory;

use App\Enums\Biodegradability;
use App\Enums\CatalogStatus;
use App\Enums\CategoryIcon;
use App\Enums\Recyclability;
use App\Enums\WasteUnit;
use App\Http\Requests\WasteCategory\Concerns\CatalogRules;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/** POST /admin/waste-categories (JSON or multipart with `image`). */
class StoreWasteCategoryRequest extends FormRequest
{
    use CatalogRules;

    public function authorize(): bool
    {
        return true; // Route middleware checks waste-categories.manage.
    }

    public function rules(): array
    {
        return [
            // Unique across archived rows too: the database index includes them.
            'name' => ['required', 'string', 'min:2', 'max:100', Rule::unique('waste_categories', 'name')],
            'slug' => [...$this->slugRules(), Rule::unique('waste_categories', 'slug')],
            'description' => ['nullable', 'string', 'max:1000'],
            'icon' => ['sometimes', 'nullable', Rule::enum(CategoryIcon::class)],
            'image' => $this->imageRules(),
            'unit' => ['required', Rule::enum(WasteUnit::class)],
            'recyclable' => ['sometimes', Rule::enum(Recyclability::class)],
            'biodegradable' => ['sometimes', Rule::enum(Biodegradability::class)],
            'recycling_info' => ['nullable', 'string', 'max:2000'],
            'disposal_guidance' => ['nullable', 'string', 'max:2000'],
            'safety_notice' => ['nullable', 'string', 'max:1000'],
            'points_per_unit' => ['sometimes', 'numeric', 'min:0', 'max:10000'],
            'sort_order' => ['sometimes', 'integer', 'min:0', 'max:65535'],
            'status' => ['sometimes', Rule::enum(CatalogStatus::class)],
        ];
    }

    public function messages(): array
    {
        return $this->imageMessages() + [
            'name.unique' => 'A category with this name already exists (it may be archived).',
            'slug.unique' => 'This slug is already used by another category (it may be archived).',
        ];
    }
}
