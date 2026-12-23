<?php

namespace App\Http\Requests\WasteReport;

use App\Enums\WasteReportStatus;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/** PATCH /admin/waste-reports/{id}/status. The allowed moves are checked in WasteReportService. */
class UpdateWasteReportStatusRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'status' => ['required', Rule::enum(WasteReportStatus::class)],
            // Shown to the reporter. Required for rejections and steps back.
            'reason' => ['nullable', 'string', 'max:1000'],
            // Staff only.
            'internal_note' => ['nullable', 'string', 'max:2000'],
        ];
    }
}
