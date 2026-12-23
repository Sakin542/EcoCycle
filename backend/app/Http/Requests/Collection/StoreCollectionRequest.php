<?php

namespace App\Http\Requests\Collection;

use App\Enums\CollectionRequestType;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * POST /collection-requests. Address ownership, active category / item and the slot's
 * availability are checked in CollectionRequestService and CollectionSchedulingService.
 */
class StoreCollectionRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        $optional = $this->isMethod('PUT') ? 'sometimes' : 'required';
        $max = (int) config('ecocycle.collection.max_days_ahead');

        return [
            'address_id' => [$optional, 'integer', 'min:1'],
            'waste_category_id' => [$optional, 'integer', 'min:1'],
            'waste_item_id' => ['nullable', 'integer', 'min:1'],
            'request_type' => [$optional, Rule::enum(CollectionRequestType::class)],
            'waste_report_id' => ['nullable', 'integer', 'min:1', 'required_if:request_type,report_cleanup'],
            'waste_description' => ['nullable', 'string', 'max:2000'],
            'estimated_quantity' => ['nullable', 'numeric', 'gt:0', 'max:100000'],
            'quantity_unit' => ['nullable', Rule::in(['kg', 'item', 'liter'])],
            'requested_date' => [$optional, 'date_format:Y-m-d', 'after_or_equal:today', "before_or_equal:+{$max} days"],
            'pickup_time_slot_id' => [$optional, 'integer', 'min:1'],
            'special_instructions' => ['nullable', 'string', 'max:1000'],
        ];
    }

    public function messages(): array
    {
        return [
            'requested_date.after_or_equal' => 'Choose a date from today onwards.',
            'requested_date.before_or_equal' => 'Pickups can be booked up to '.config('ecocycle.collection.max_days_ahead').' days ahead.',
            'estimated_quantity.gt' => 'The quantity must be more than zero.',
            'waste_report_id.required_if' => 'Choose the waste report this cleanup is for.',
        ];
    }
}
