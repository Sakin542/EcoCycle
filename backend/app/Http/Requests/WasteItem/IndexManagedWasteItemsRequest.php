<?php

namespace App\Http\Requests\WasteItem;

use Illuminate\Validation\Rule;

/** Admin item list: GET /admin/waste-items. */
class IndexManagedWasteItemsRequest extends IndexWasteItemsRequest
{
    public function rules(): array
    {
        return parent::rules() + [
            'waste_category_id' => ['nullable', 'integer', 'min:1'],
            'status' => ['nullable', Rule::in(['active', 'inactive', 'archived', 'all'])],
        ];
    }
}
