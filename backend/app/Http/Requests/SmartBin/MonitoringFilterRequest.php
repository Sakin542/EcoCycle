<?php

namespace App\Http\Requests\SmartBin;

use App\Enums\BinType;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/** Filters for the bin monitoring dashboard and its tables (STEP 15). */
class MonitoringFilterRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'area' => ['nullable', 'string', 'max:100'],
            'bin_type' => ['nullable', Rule::enum(BinType::class)],
            'waste_category_id' => ['nullable', 'integer', 'min:1'],
            'status' => ['nullable', 'string', 'max:20'],
            'type' => ['nullable', 'string', 'max:20'],
            'smart_bin_id' => ['nullable', 'integer', 'min:1'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
            'page' => ['nullable', 'integer', 'min:1'],
        ];
    }
}
