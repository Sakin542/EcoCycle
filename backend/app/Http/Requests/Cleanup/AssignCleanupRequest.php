<?php

namespace App\Http\Requests\Cleanup;

use App\Enums\WasteReportPriority;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * POST /admin/cleanup-assignments (create a job for an approved report) and
 * PATCH /admin/cleanup-assignments/{id}/assign (give it a collector, or reassign).
 * Whether the collector and vehicle may be used is checked in CleanupAssignmentService.
 */
class AssignCleanupRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        $creating = $this->routeIs('api.v1.admin.cleanup-assignments.store');

        return [
            'waste_report_id' => [$creating ? 'required' : 'prohibited', 'integer', 'min:1'],
            'collector_id' => [$creating ? 'nullable' : 'required', 'integer', 'min:1'],
            'vehicle_id' => ['nullable', 'integer', 'min:1'],
            'scheduled_at' => ['nullable', 'date', 'after:now', 'before:+1 year'],
            'priority' => [$creating ? 'nullable' : 'prohibited', Rule::enum(WasteReportPriority::class)],
            'instructions' => [$creating ? 'nullable' : 'prohibited', 'string', 'max:2000'],
            'note' => ['nullable', 'string', 'max:1000'],
        ];
    }

    public function messages(): array
    {
        return [
            'scheduled_at.after' => 'Choose a time in the future.',
            'collector_id.required' => 'Choose the collector.',
        ];
    }
}
