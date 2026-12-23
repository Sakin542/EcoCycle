<?php

namespace App\Http\Requests\Cleanup;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * PATCH /admin/cleanup-assignments/{id}/review-completion.
 * decision: approve | reject | request_evidence. Notes are required unless approving.
 */
class ReviewCleanupCompletionRequest extends FormRequest
{
    public const DECISIONS = ['approve', 'reject', 'request_evidence'];

    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'decision' => ['required', Rule::in(self::DECISIONS)],
            'review_notes' => ['nullable', 'string', 'max:2000', 'required_unless:decision,approve'],
        ];
    }

    public function messages(): array
    {
        return ['review_notes.required_unless' => 'Tell the collector what is missing or needs redoing.'];
    }
}
