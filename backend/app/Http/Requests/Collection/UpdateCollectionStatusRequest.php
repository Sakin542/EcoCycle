<?php

namespace App\Http\Requests\Collection;

use App\Enums\CollectionRequestStatus;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/** PATCH /admin/collections/{id}/status, plus approve / reject. Allowed moves are checked in the service. */
class UpdateCollectionStatusRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        $status = $this->routeIs('api.v1.admin.collections.status');
        $reject = $this->routeIs('api.v1.admin.collection-requests.reject');

        return [
            'status' => [$status ? 'required' : 'prohibited', Rule::enum(CollectionRequestStatus::class)],
            'reason' => [$reject ? 'required' : 'nullable', 'string', 'min:'.($reject ? 5 : 0), 'max:1000'],
            'notes' => ['nullable', 'string', 'max:1000'],
        ];
    }

    public function messages(): array
    {
        return ['reason.required' => 'Give a reason; the resident will see it.'];
    }
}
