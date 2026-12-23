<?php

namespace App\Http\Requests\WasteReport;

use App\Enums\WasteReportPriority;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/** PATCH /admin/waste-reports/{id}/priority. */
class UpdateWasteReportPriorityRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'priority' => ['required', Rule::enum(WasteReportPriority::class)],
            'reason' => ['required', 'string', 'min:3', 'max:500'],
        ];
    }
}
