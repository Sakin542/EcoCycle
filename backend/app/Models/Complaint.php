<?php

namespace App\Models;

use App\Enums\ComplaintPriority;
use App\Enums\ComplaintStatus;
use App\Models\Concerns\RecordsAudit;
use Database\Factories\ComplaintFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;

class Complaint extends Model
{
    /** @use HasFactory<ComplaintFactory> */
    use HasFactory, RecordsAudit, SoftDeletes;

    /** user_id via $user->complaints(); priority, status and resolution are staff-managed. */
    protected $fillable = [
        'collection_request_id',
        'subject',
        'description',
        'image_path',
    ];

    protected $attributes = [
        'priority' => 'medium',
        'status' => 'open',
    ];

    protected function casts(): array
    {
        return [
            'priority' => ComplaintPriority::class,
            'status' => ComplaintStatus::class,
            'resolved_at' => 'datetime',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function collectionRequest(): BelongsTo
    {
        return $this->belongsTo(CollectionRequest::class)->withTrashed();
    }

    /** @param Builder<Complaint> $query */
    public function scopeOpen(Builder $query): void
    {
        $query->whereIn('status', [ComplaintStatus::Open->value, ComplaintStatus::InProgress->value]);
    }
}
