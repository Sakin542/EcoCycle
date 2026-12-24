<?php

namespace App\Http\Requests\RecyclingCenter;

use Illuminate\Foundation\Http\FormRequest;

/** A review: 1-5 stars and an optional comment (plain text, limited length). */
class ReviewRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        $s = $this->isMethod('put') || $this->isMethod('patch') ? ['sometimes'] : [];

        return [
            'rating' => [...$s, 'required', 'integer', 'between:1,5'],
            'comment' => ['nullable', 'string', 'max:'.(int) config('ecocycle.recycling_centers.review_max_chars')],
        ];
    }
}
