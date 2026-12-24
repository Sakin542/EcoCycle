<?php

namespace App\Http\Requests\BinAlert;

use App\Enums\AlertSeverity;
use App\Enums\BinAlertType;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/** GET /admin/smart-bin-alerts: status = unresolved (default) | open | acknowledged | resolved | all. */
class BinAlertIndexRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'status' => ['nullable', 'in:unresolved,open,acknowledged,resolved,all'],
            'type' => ['nullable', Rule::enum(BinAlertType::class)],
            'severity' => ['nullable', Rule::enum(AlertSeverity::class)],
            'smart_bin_id' => ['nullable', 'integer', 'min:1'],
            'area' => ['nullable', 'string', 'max:100'],
            'search' => ['nullable', 'string', 'max:100'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
            'page' => ['nullable', 'integer', 'min:1'],
        ];
    }
}
