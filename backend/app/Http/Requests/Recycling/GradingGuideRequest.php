<?php

namespace App\Http\Requests\Recycling;

use App\Enums\MaterialGrade;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/** POST /admin/recycling/grading-guides (STEP 18): what a grade means for a category or one item. */
class GradingGuideRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'waste_category_id' => ['required', 'integer', 'exists:waste_categories,id'],
            'waste_item_id' => ['nullable', 'integer', 'exists:waste_items,id'],
            'grade' => ['required', Rule::enum(MaterialGrade::class)],
            'description' => ['required', 'string', 'max:2000'],
            'active' => ['nullable', 'boolean'],
            'photo' => ['nullable', 'file', 'mimes:jpg,jpeg,png,webp', 'max:'.(int) config('ecocycle.recycling.max_photo_kb')],
            'remove_photo' => ['nullable', 'boolean'],
        ];
    }
}
