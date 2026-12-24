<?php

namespace App\Http\Requests\RecyclingCenter;

use App\Enums\RecyclingSource;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/** POST …/records: waste received (an EcoCycle pickup, or another source). confirm = true after a capacity warning. */
class ReceiveRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'source' => ['nullable', Rule::enum(RecyclingSource::class)],
            'collection_id' => ['nullable', 'required_if:source,collection', 'integer', 'min:1'],
            'waste_category_id' => ['nullable', 'integer', 'exists:waste_categories,id'],
            'received_weight' => ['nullable', 'numeric', 'min:0.01', 'max:1000000'],
            'supplier_note' => ['nullable', 'string', 'max:255'],
            'transaction_date' => ['nullable', 'date'],
            'notes' => ['nullable', 'string', 'max:1000'],
            'confirm' => ['nullable', 'boolean'],
        ];
    }
}
