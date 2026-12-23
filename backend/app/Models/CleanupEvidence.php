<?php

namespace App\Models;

use App\Enums\CleanupEvidenceType;
use App\Models\Concerns\RecordsAudit;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * A before or after photo of a cleanup (STEP 09). The uploaded file is kept exactly as
 * received, with its SHA-256 hash. Rows are never edited; a withdrawn photo is soft
 * deleted (the file stays on disk) and audited, so evidence can't be silently replaced.
 */
class CleanupEvidence extends Model
{
    use RecordsAudit, SoftDeletes;

    protected $table = 'cleanup_evidences';

    /** Written only by CleanupEvidenceService. */
    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'image_type' => CleanupEvidenceType::class,
            'file_size' => 'integer',
            'width' => 'integer',
            'height' => 'integer',
            'latitude' => 'decimal:7',
            'longitude' => 'decimal:7',
            'captured_at' => 'datetime',
            'uploaded_at' => 'datetime',
        ];
    }

    public function assignment(): BelongsTo
    {
        return $this->belongsTo(CleanupAssignment::class, 'cleanup_assignment_id');
    }

    public function uploader(): BelongsTo
    {
        return $this->belongsTo(User::class, 'uploaded_by')->withTrashed();
    }
}
