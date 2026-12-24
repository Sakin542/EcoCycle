<?php

namespace App\Http\Requests\RecyclingCenter;

use App\Enums\ProcessingStatus;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/** PATCH …/records/{record}/status: the next step, with weights to complete or reject. */
class MoveRecordRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'status' => ['required', Rule::enum(ProcessingStatus::class)],
            'recycled_weight' => ['nullable', 'numeric', 'min:0', 'max:1000000'],
            'rejected_weight' => ['nullable', 'numeric', 'min:0', 'max:1000000'],
            'note' => ['nullable', 'string', 'max:500'],
            'loss_note' => ['nullable', 'string', 'max:255'],
        ];
    }
}
