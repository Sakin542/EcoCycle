<?php

namespace App\Http\Requests\WasteItem;

use App\Enums\CatalogStatus;
use App\Enums\WasteUnit;
use App\Http\Requests\WasteCategory\Concerns\CatalogRules;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/** POST /admin/waste-items (JSON or multipart with `image`). */
class StoreWasteItemRequest extends FormRequest
{
    use CatalogRules;

    public function authorize(): bool
    {
        return true; // Route middleware checks waste-categories.manage.
    }

    public function rules(): array
    {
        return [
            // Archived categories take no new items.
            'waste_category_id' => ['required', 'integer', Rule::exists('waste_categories', 'id')->whereNull('deleted_at')],
            'name' => ['required', 'string', 'min:2', 'max:120',
                Rule::unique('waste_items', 'name')->where('waste_category_id', $this->input('waste_category_id'))],
            'slug' => [...$this->slugRules(140), Rule::unique('waste_items', 'slug')],
            'description' => ['nullable', 'string', 'max:1000'],
            'image' => $this->imageRules(),
            'unit' => ['sometimes', Rule::enum(WasteUnit::class)],
            'estimated_price' => ['nullable', 'numeric', 'min:0', 'max:99999999'],
            'is_recyclable' => ['sometimes', 'boolean'],
            'status' => ['sometimes', Rule::enum(CatalogStatus::class)],
        ];
    }

    public function messages(): array
    {
        return $this->imageMessages() + [
            'waste_category_id.exists' => 'Choose a category that exists and is not archived.',
            'name.unique' => 'This category already has an item with this name.',
            'slug.unique' => 'This slug is already used by another item.',
        ];
    }
}
