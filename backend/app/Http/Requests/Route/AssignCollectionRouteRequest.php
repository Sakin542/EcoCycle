<?php

namespace App\Http\Requests\Route;

use Illuminate\Foundation\Http\FormRequest;

/** PATCH /admin/collection-routes/{route}/assign. Every pickup is checked by CollectionAssignmentService. */
class AssignCollectionRouteRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'collector_id' => ['nullable', 'integer', 'min:1'],
            'vehicle_id' => ['nullable', 'integer', 'min:1'],
            'notes' => ['nullable', 'string', 'max:500'],
        ];
    }
}
