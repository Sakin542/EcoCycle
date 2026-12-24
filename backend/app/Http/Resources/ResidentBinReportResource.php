<?php

namespace App\Http\Resources;

use App\Enums\BinProblemStatus;
use App\Enums\BinReportReview;
use App\Models\SmartBinProblemReporter;
use App\Services\SmartBins\BinReportService;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * A resident's own bin report and its result (STEP 15). Never shows who else reported it, nor
 * who checked it: only how many people reported the same problem.
 *
 * @mixin SmartBinProblemReporter
 */
class ResidentBinReportResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        $p = $this->problem;
        [$state, $label] = match (true) {
            $p->review_result === BinReportReview::Rejected => ['not_confirmed', 'Not confirmed'],
            $p->status === BinProblemStatus::Resolved => ['resolved', 'Resolved'],
            $p->review_result === BinReportReview::Confirmed => ['confirmed', 'Confirmed'],
            default => ['waiting', 'Waiting for a check'],
        };

        return [
            'id' => $this->id,
            'type' => $this->type?->value,
            'type_label' => $this->type?->label(),
            'note' => $this->note,
            'photo_url' => app(BinReportService::class)->photoUrl($this->photo_path),
            'location_shared' => $this->latitude !== null,
            'distance_m' => $this->distance_m,
            'bin' => $this->smartBin ? [
                'id' => $this->smartBin->id,
                'bin_code' => $this->smartBin->bin_code,
                'name' => $this->smartBin->name,
                'location_text' => $this->smartBin->locationText(),
                'latitude' => (float) $this->smartBin->latitude,
                'longitude' => (float) $this->smartBin->longitude,
            ] : null,
            'result' => $state,
            'result_label' => $label,
            'result_note' => $p->review_result === BinReportReview::Rejected ? $p->review_note : ($p->status === BinProblemStatus::Resolved ? $p->resolution_note : $p->review_note),
            'checked_at' => $p->reviewed_at?->toIso8601String(),
            'resolved_at' => $p->resolved_at?->toIso8601String(),
            'people_reported' => $p->reporter_count,
            'created_at' => $this->created_at?->toIso8601String(),
        ];
    }
}
