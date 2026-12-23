<?php

namespace App\Http\Requests\WasteCategory;

use Illuminate\Validation\Rule;

/** Admin category list: GET /admin/waste-categories (adds status, including archived). */
class IndexManagedWasteCategoriesRequest extends IndexWasteCategoriesRequest
{
    public const STATUSES = ['active', 'inactive', 'archived', 'all'];

    public function rules(): array
    {
        return parent::rules() + [
            'status' => ['nullable', Rule::in(self::STATUSES)],
        ];
    }
}
