<?php

namespace App\Http\Requests\WasteItem;

use App\Http\Requests\WasteCategory\Concerns\CatalogRules;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/** Public item lists: GET /waste-items and GET /waste-categories/{slug}/items. */
class IndexWasteItemsRequest extends FormRequest
{
    use CatalogRules;

    public const SORTABLE = ['name', 'estimated_price', 'created_at'];

    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        $sorts = collect(self::SORTABLE)->flatMap(fn ($c) => [$c, "-{$c}"])->all();

        return [
            'search' => ['nullable', 'string', 'max:100'],
            'category' => ['nullable', 'string', 'max:120'],
            'is_recyclable' => $this->booleanQuery(),
            'sort' => ['nullable', Rule::in($sorts)],
            'per_page' => $this->perPage(),
            'page' => ['nullable', 'integer', 'min:1'],
        ];
    }
}
