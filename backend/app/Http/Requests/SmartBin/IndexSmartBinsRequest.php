<?php

namespace App\Http\Requests\SmartBin;

use App\Enums\BinCondition;
use App\Enums\BinType;
use App\Enums\SmartBinStatus;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/** Filters for the bin lists and map (staff and collectors). */
class IndexSmartBinsRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'search' => ['nullable', 'string', 'max:100'],
            'area' => ['nullable', 'string', 'max:100'],
            'status' => ['nullable', Rule::enum(SmartBinStatus::class)],
            'condition' => ['nullable', Rule::enum(BinCondition::class)],
            'bin_type' => ['nullable', Rule::enum(BinType::class)],
            'waste_category_id' => ['nullable', 'integer', 'min:1'],
            'needs_emptying' => ['nullable', 'boolean'],
            'open_problems' => ['nullable', 'boolean'],
            'archived' => ['nullable', 'in:with,only'],
            'sort' => ['nullable', 'in:bin_code,current_fill_percentage,last_reading_at,created_at'],
            'direction' => ['nullable', 'in:asc,desc'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
            'page' => ['nullable', 'integer', 'min:1'],
        ];
    }
}
