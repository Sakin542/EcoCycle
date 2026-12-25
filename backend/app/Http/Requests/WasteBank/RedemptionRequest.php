<?php

namespace App\Http\Requests\WasteBank;

use App\Enums\RedemptionMethod;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * POST /waste-bank/redemptions (STEP 19): a payout request. The password is typed again. The
 * amount is a decimal string. Receiver details are only for wallet and bank transfers and are
 * never echoed back.
 */
class RedemptionRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'amount' => ['required', 'string', 'regex:/^\d{1,8}(\.\d{1,2})?$/'],
            'method' => ['required', Rule::enum(RedemptionMethod::class)],
            'recycling_center_id' => ['required_if:method,cash_at_center', 'nullable', 'integer', 'min:1'],
            'receiver' => ['required_unless:method,cash_at_center', 'nullable', 'array'],
            'receiver.provider' => ['nullable', 'string', 'max:20'],
            'receiver.number' => ['nullable', 'string', 'max:20'],
            'receiver.bank_name' => ['nullable', 'string', 'max:80'],
            'receiver.account_name' => ['nullable', 'string', 'max:80'],
            'receiver.account_number' => ['nullable', 'string', 'max:30'],
            'receiver.branch' => ['nullable', 'string', 'max:80'],
            'password' => ['required', 'string', 'max:255'],
            'client_key' => ['nullable', 'string', 'max:64'],
        ];
    }

    public function messages(): array
    {
        return ['amount.regex' => 'Enter the amount in BDT with at most 2 decimals.'];
    }
}
