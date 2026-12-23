<?php

namespace App\Http\Requests\Cleanup;

use App\Enums\CleanupAssignmentStatus;
use App\Enums\WasteReportPriority;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/** GET /admin/cleanup-assignments and GET /cleanup-assignments (the collector's own). */
class IndexCleanupAssignmentsRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'search' => ['nullable', 'string', 'max:100'],
            'status' => ['nullable', Rule::enum(CleanupAssignmentStatus::class)],
            'priority' => ['nullable', Rule::enum(WasteReportPriority::class)],
            'collector_id' => ['nullable', 'integer', 'min:1'],
            'vehicle_id' => ['nullable', 'integer', 'min:1'],
            'awaiting_review' => ['nullable', 'boolean'],
            'include_closed' => ['nullable', 'boolean'],
            'from' => ['nullable', 'date_format:Y-m-d'],
            'to' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:from'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:'.config('ecocycle.pagination.max_per_page')],
            'page' => ['nullable', 'integer', 'min:1'],
        ];
    }
}
