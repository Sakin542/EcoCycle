<?php

namespace App\Http\Requests\SmartBin;

use App\Enums\InspectionResult;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/** POST …/bin-inspections/{inspection}/complete (multipart, STEP 15). */
class CompleteInspectionRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        $items = [];
        foreach (InspectionResult::CHECKLIST as $item) {
            $items["checklist.{$item}"] = ['required', 'in:ok,problem'];
        }

        return [
            'fill_percentage' => ['required', 'integer', 'between:0,100'],
            'checklist' => ['required', 'array'],
            ...$items,
            'result' => ['required', Rule::enum(InspectionResult::class)],
            'notes' => ['nullable', 'required_unless:result,good', 'string', 'max:1000'],
            'photo' => ['nullable', 'file', 'mimes:jpg,jpeg,png,webp', 'max:'.(int) config('ecocycle.smart_bins.max_photo_kb')],
        ];
    }

    public function messages(): array
    {
        return ['notes.required_unless' => 'Say what needs cleaning or repair.'];
    }
}
