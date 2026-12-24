<?php

namespace App\Http\Requests\SmartBin;

use App\Enums\BinProblemType;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/** POST …/problem-reports (multipart): type, description, optional photo. */
class BinProblemRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'type' => ['required', Rule::enum(BinProblemType::class)],
            'description' => ['nullable', 'required_if:type,other', 'string', 'max:1000'],
            'photo' => ['nullable', 'file', 'image', 'mimes:jpg,jpeg,png,webp', 'max:'.(int) config('ecocycle.smart_bins.max_photo_kb')],
        ];
    }
}
