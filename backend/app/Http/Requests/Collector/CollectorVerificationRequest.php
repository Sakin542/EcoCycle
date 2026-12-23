<?php

namespace App\Http\Requests\Collector;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/** PATCH /admin/collectors/{id}/verification and /admin/collections/{id}/verify-proof: verified | rejected (+ note, required to reject). */
class CollectorVerificationRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'decision' => ['required', Rule::in(['verified', 'rejected'])],
            'note' => ['nullable', 'string', 'max:1000', 'required_if:decision,rejected'],
        ];
    }

    public function messages(): array
    {
        return ['note.required_if' => 'Give a reason for rejecting.'];
    }
}
