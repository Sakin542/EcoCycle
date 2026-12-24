<?php

namespace App\Http\Requests\Recycling;

use App\Enums\GradeReason;
use App\Enums\MaterialGrade;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/** PATCH /admin/recycling/items/{item}/correct (STEP 18): admins only, after completion, with a reason. */
class CorrectItemRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'reason' => ['required', 'string', 'max:255'],
            'received_weight_kg' => ['nullable', 'numeric', 'min:0', 'max:100000'],
            'accepted_weight_kg' => ['nullable', 'numeric', 'min:0', 'max:100000'],
            'rejected_weight_kg' => ['nullable', 'numeric', 'min:0', 'max:100000'],
            'grade' => ['nullable', Rule::enum(MaterialGrade::class)],
            'grade_reason' => ['nullable', Rule::enum(GradeReason::class)],
            'grade_reason_text' => ['nullable', 'string', 'max:255'],
        ];
    }
}
