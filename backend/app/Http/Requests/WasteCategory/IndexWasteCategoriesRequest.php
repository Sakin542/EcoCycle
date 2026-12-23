<?php

namespace App\Http\Requests\WasteCategory;

use App\Enums\Biodegradability;
use App\Enums\Recyclability;
use App\Http\Requests\WasteCategory\Concerns\CatalogRules;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/** Public category list: GET /waste-categories. */
class IndexWasteCategoriesRequest extends FormRequest
{
    use CatalogRules;

    public const SORTABLE = ['name', 'sort_order', 'points_per_unit', 'items_count', 'created_at'];

    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        $sorts = collect(self::SORTABLE)->flatMap(fn ($c) => [$c, "-{$c}"])->all();

        return [
            // Matches category name/description and the names of its items.
            'search' => ['nullable', 'string', 'max:100'],
            'recyclable' => ['nullable', Rule::in([...Recyclability::values(), 'any'])],
            'biodegradable' => ['nullable', Rule::in(Biodegradability::values())],
            // Older clients: true = recyclable in any way, false = not recyclable.
            'is_recyclable' => $this->booleanQuery(),
            'sort' => ['nullable', Rule::in($sorts)],
            'per_page' => $this->perPage(),
            'page' => ['nullable', 'integer', 'min:1'],
        ];
    }
}
