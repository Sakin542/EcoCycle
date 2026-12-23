<?php

namespace App\Http\Requests\Verification;

use Illuminate\Foundation\Http\FormRequest;

/**
 * PATCH /admin/waste-reports/{id}/start-review | approve | reject | request-evidence.
 * `reason` is shown to the reporter and is required to reject or to ask for more
 * evidence; `internal_notes` stay with staff.
 */
class VerifyWasteReportRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        $needsReason = $this->routeIs('api.v1.admin.waste-reports.reject', 'api.v1.admin.waste-reports.request-evidence');

        return [
            'reason' => [$needsReason ? 'required' : 'nullable', 'string', 'min:'.($needsReason ? 5 : 0), 'max:1000'],
            'internal_notes' => ['nullable', 'string', 'max:2000'],
        ];
    }

    public function messages(): array
    {
        return [
            'reason.required' => $this->routeIs('api.v1.admin.waste-reports.reject')
                ? 'Give a reason for rejecting this report; the reporter will see it.'
                : 'Explain what extra evidence is needed; the reporter will see it.',
            'reason.min' => 'Write at least a few words so the reporter understands.',
        ];
    }
}
