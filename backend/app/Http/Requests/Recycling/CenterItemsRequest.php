<?php

namespace App\Http\Requests\Recycling;

use App\Enums\GradeReason;
use App\Enums\MaterialGrade;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * PUT …/items and POST …/complete at the counter (STEP 18): weights in kg, grade and reason per
 * material; rows without id are materials staff added. suggestion_shown / _before_choice: what the
 * screen showed of the AI suggestion (recorded for the accuracy page, never used as the grade).
 */
class CenterItemsRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        $complete = str_ends_with($this->path(), '/complete');

        return [
            'confirm' => ['nullable', 'boolean'],
            'items' => [$complete ? 'nullable' : 'required', 'array', 'min:1', 'max:20'],
            'items.*.id' => ['nullable', 'integer', 'min:1'],
            'items.*.waste_category_id' => ['required', 'integer', 'min:1'],
            'items.*.waste_item_id' => ['nullable', 'integer', 'min:1'],
            'items.*.received_weight_kg' => ['nullable', 'numeric', 'min:0', 'max:100000'],
            'items.*.accepted_weight_kg' => ['nullable', 'numeric', 'min:0', 'max:100000'],
            'items.*.rejected_weight_kg' => ['nullable', 'numeric', 'min:0', 'max:100000'],
            'items.*.grade' => ['nullable', Rule::enum(MaterialGrade::class)],
            'items.*.grade_reason' => ['nullable', Rule::enum(GradeReason::class)],
            'items.*.grade_reason_text' => ['nullable', 'string', 'max:255'],
            'items.*.note' => ['nullable', 'string', 'max:500'],
            'items.*.suggestion_shown' => ['nullable', 'boolean'],
            'items.*.suggestion_before_choice' => ['nullable', 'boolean'],
        ];
    }
}
