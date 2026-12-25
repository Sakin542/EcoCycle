<?php

namespace App\Http\Requests\WasteBank;

use Illuminate\Foundation\Http\FormRequest;

/** POST /admin/waste-bank/accounts/{bank}/adjustments (STEP 19): a credit, a debit or a reversal, always with a reason. */
class AdjustmentRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'kind' => ['required', 'in:credit,debit,reversal'],
            'amount' => ['required_unless:kind,reversal', 'nullable', 'string', 'regex:/^\d{1,8}(\.\d{1,2})?$/'],
            'transaction_id' => ['required_if:kind,reversal', 'nullable', 'integer', 'min:1'],
            'reason' => ['required', 'string', 'min:3', 'max:255'],
        ];
    }

    public function messages(): array
    {
        return ['amount.regex' => 'Enter the amount in BDT with at most 2 decimals.'];
    }
}
