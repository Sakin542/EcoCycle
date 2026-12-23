<?php

namespace App\Http\Requests\Cleanup;

use Illuminate\Foundation\Http\FormRequest;

/** POST /cleanup-assignments/{id}/submit-completion. After photos are checked in the service. */
class SubmitCleanupCompletionRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return ['completion_notes' => ['nullable', 'string', 'max:2000']];
    }
}
