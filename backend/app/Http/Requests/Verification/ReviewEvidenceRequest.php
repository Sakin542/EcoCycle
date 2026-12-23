<?php

namespace App\Http\Requests\Verification;

use App\Enums\EvidenceAssessment;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/** PATCH /admin/waste-reports/{id}/evidence-review: mark the evidence sufficient or insufficient. */
class ReviewEvidenceRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'evidence_status' => ['required', Rule::enum(EvidenceAssessment::class)],
            'internal_notes' => ['nullable', 'string', 'max:2000'],
        ];
    }
}
