<?php

namespace App\Http\Requests\RecyclingCenter;

use Illuminate\Foundation\Http\FormRequest;

/** PATCH /admin/recycling-records/{record}/correct: admin only, with a reason. */
class CorrectRecordRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'reason' => ['required', 'string', 'max:255'],
            'status' => ['nullable', 'in:completed,rejected'],
            'received_weight' => ['nullable', 'numeric', 'min:0.01', 'max:1000000'],
            'recycled_weight' => ['nullable', 'numeric', 'min:0', 'max:1000000'],
            'rejected_weight' => ['nullable', 'numeric', 'min:0', 'max:1000000'],
            'loss_note' => ['nullable', 'string', 'max:255'],
        ];
    }
}
