<?php

namespace App\Http\Requests\Verification;

use App\Enums\DuplicateReviewStatus;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * PATCH /admin/waste-report-duplicates/{id}/review.
 * decision: confirmed (duplicate) | separate (different incidents) | related (linked, both kept open).
 */
class ReviewDuplicateReportRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'decision' => ['required', Rule::in([DuplicateReviewStatus::Confirmed->value, DuplicateReviewStatus::Separate->value, DuplicateReviewStatus::Related->value])],
            'review_notes' => ['nullable', 'string', 'max:2000'],
        ];
    }
}
