<?php

namespace App\Http\Requests\WasteCategory;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class IndexWasteCategoriesRequest extends FormRequest
{
    public const SORTABLE = ['name', 'sort_order', 'points_per_unit', 'created_at'];

    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        $sorts = collect(self::SORTABLE)->flatMap(fn ($c) => [$c, "-{$c}"])->all();
        $bool = Rule::in(['0', '1', 'true', 'false', 0, 1, true, false]);

        return [
            'search' => ['nullable', 'string', 'max:100'],
            'is_recyclable' => ['nullable', $bool],
            // Only honoured for users who can manage categories.
            'include_inactive' => ['nullable', $bool],
            'sort' => ['nullable', Rule::in($sorts)],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:'.config('ecocycle.pagination.max_per_page')],
            'page' => ['nullable', 'integer', 'min:1'],
        ];
    }
}
