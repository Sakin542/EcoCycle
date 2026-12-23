<?php

namespace App\Http\Requests\Cleanup;

use App\Enums\CleanupAssignmentStatus;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/** PATCH /cleanup-assignments/{id}/status. Allowed moves are checked in CleanupAssignmentService. */
class UpdateCleanupStatusRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'status' => ['required', Rule::enum(CleanupAssignmentStatus::class)],
            'scheduled_at' => ['nullable', 'date', 'after:now', 'before:+1 year', 'required_if:status,scheduled'],
            'reason' => ['nullable', 'string', 'max:1000', 'required_if:status,cancelled'],
        ];
    }

    public function messages(): array
    {
        return [
            'scheduled_at.required_if' => 'Choose the date and time of the cleanup.',
            'scheduled_at.after' => 'Choose a time in the future.',
            'reason.required_if' => 'Give a reason for cancelling the cleanup.',
        ];
    }
}
