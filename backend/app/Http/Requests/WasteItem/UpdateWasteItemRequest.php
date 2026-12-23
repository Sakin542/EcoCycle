<?php

namespace App\Http\Requests\WasteItem;

use App\Enums\CatalogStatus;
use App\Enums\WasteUnit;
use App\Http\Requests\WasteCategory\Concerns\CatalogRules;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/** PUT /admin/waste-items/{id}; partial updates allowed. Multipart: POST with _method=PUT. */
class UpdateWasteItemRequest extends FormRequest
{
    use CatalogRules;

    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        $item = $this->route('waste_item');
        $categoryId = $this->input('waste_category_id', $item?->waste_category_id);

        return [
            'waste_category_id' => ['sometimes', 'required', 'integer', Rule::exists('waste_categories', 'id')->whereNull('deleted_at')],
            'name' => ['sometimes', 'required', 'string', 'min:2', 'max:120',
                Rule::unique('waste_items', 'name')->where('waste_category_id', $categoryId)->ignore($item?->id)],
            'slug' => [...$this->slugRules(140), Rule::unique('waste_items', 'slug')->ignore($item?->id)],
            'description' => ['sometimes', 'nullable', 'string', 'max:1000'],
            'image' => $this->imageRules(),
            'remove_image' => ['sometimes', 'boolean', 'prohibits:image'],
            'unit' => ['sometimes', Rule::enum(WasteUnit::class)],
            'estimated_price' => ['sometimes', 'nullable', 'numeric', 'min:0', 'max:99999999'],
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
