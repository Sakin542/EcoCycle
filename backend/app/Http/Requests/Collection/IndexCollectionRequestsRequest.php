<?php

namespace App\Http\Requests\Collection;

use App\Enums\CollectionRequestStatus;
use App\Enums\CollectionRequestType;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/** Lists of pickups: GET /collection-requests, /collection-history and their /admin versions. */
class IndexCollectionRequestsRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'search' => ['nullable', 'string', 'max:100'],
            'status' => ['nullable', Rule::enum(CollectionRequestStatus::class)],
            'request_type' => ['nullable', Rule::enum(CollectionRequestType::class)],
            'waste_category_id' => ['nullable', 'integer', 'min:1'],
            'pickup_time_slot_id' => ['nullable', 'integer', 'min:1'],
            'collector_id' => ['nullable', 'integer', 'min:1'],
            'vehicle_id' => ['nullable', 'integer', 'min:1'],
            'area' => ['nullable', 'string', 'max:100'],
            'proof' => ['nullable', Rule::in(['pending', 'verified', 'rejected'])],
            'from' => ['nullable', 'date_format:Y-m-d'],
            'to' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:from'],
            'sort' => ['nullable', Rule::in(['requested_date', '-requested_date', 'created_at', '-created_at', 'updated_at', '-updated_at'])],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:'.config('ecocycle.pagination.max_per_page')],
            'page' => ['nullable', 'integer', 'min:1'],
        ];
    }
}
