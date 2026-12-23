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

/** PUT /admin/waste-categories/{id}; partial updates allowed. Multipart: POST with _method=PUT. */
class UpdateWasteCategoryRequest extends FormRequest
{
    use CatalogRules;

    public function authorize(): bool
    {
        return true; // Route middleware checks waste-categories.manage.
    }

    public function rules(): array
    {
        $id = $this->route('waste_category')?->id;

        return [
            'name' => ['sometimes', 'required', 'string', 'min:2', 'max:100', Rule::unique('waste_categories', 'name')->ignore($id)],
            'slug' => [...$this->slugRules(), Rule::unique('waste_categories', 'slug')->ignore($id)],
            'description' => ['sometimes', 'nullable', 'string', 'max:1000'],
            'icon' => ['sometimes', 'nullable', Rule::enum(CategoryIcon::class)],
            'image' => $this->imageRules(),
            'remove_image' => ['sometimes', 'boolean', 'prohibits:image'],
            'unit' => ['sometimes', 'required', Rule::enum(WasteUnit::class)],
            'recyclable' => ['sometimes', Rule::enum(Recyclability::class)],
            'biodegradable' => ['sometimes', Rule::enum(Biodegradability::class)],
            'recycling_info' => ['sometimes', 'nullable', 'string', 'max:2000'],
            'disposal_guidance' => ['sometimes', 'nullable', 'string', 'max:2000'],
            'safety_notice' => ['sometimes', 'nullable', 'string', 'max:1000'],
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
