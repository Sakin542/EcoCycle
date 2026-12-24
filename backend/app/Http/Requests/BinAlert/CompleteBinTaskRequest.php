<?php

namespace App\Http\Requests\BinAlert;

use Illuminate\Foundation\Http\FormRequest;

/** POST /collector/bin-tasks/{task}/complete (multipart): a proof photo; the weight is optional. */
class CompleteBinTaskRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'photo' => ['required', 'file', 'mimes:jpg,jpeg,png,webp', 'max:'.(int) config('ecocycle.bin_alerts.tasks.max_photo_kb')],
            'collected_weight' => ['nullable', 'numeric', 'min:0', 'max:20000'],
            'notes' => ['nullable', 'string', 'max:1000'],
        ];
    }

    public function messages(): array
    {
        return ['photo.required' => 'Take a photo of the emptied bin.'];
    }
}
