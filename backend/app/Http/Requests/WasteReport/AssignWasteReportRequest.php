<?php

namespace App\Http\Requests\WasteReport;

use Illuminate\Foundation\Http\FormRequest;

/** POST /admin/waste-reports/{id}/assign. Whether the user may handle reports is checked in WasteReportService. */
class AssignWasteReportRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'assigned_to' => ['required', 'integer', 'exists:users,id'],
            'note' => ['nullable', 'string', 'max:1000'],
        ];
    }
}
