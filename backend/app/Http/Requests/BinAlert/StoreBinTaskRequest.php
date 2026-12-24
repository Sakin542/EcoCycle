<?php

namespace App\Http\Requests\BinAlert;

use App\Enums\BinTaskPriority;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/** POST /admin/bin-collection-tasks: a task made by hand. */
class StoreBinTaskRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'smart_bin_id' => ['required', 'integer', Rule::exists('smart_bins', 'id')->whereNull('deleted_at')],
            'reason' => ['required', 'string', 'max:255'],
            'priority' => ['nullable', Rule::enum(BinTaskPriority::class)],
            'due_at' => ['nullable', 'date', 'after:now'],
            'notes' => ['nullable', 'string', 'max:1000'],
        ];
    }
}
