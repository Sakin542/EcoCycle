<?php

namespace App\Http\Requests\WasteReport;

use Illuminate\Foundation\Http\FormRequest;

/** POST /admin/waste-reports/{id}/notes: an internal note, never shown to the reporter. */
class StoreWasteReportNoteRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return ['note' => ['required', 'string', 'min:2', 'max:2000']];
    }
}
