<?php

namespace App\Http\Resources;

use App\Models\RecyclingCenterReview;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Support\Str;

/**
 * A review (STEP 17). Everyone sees the first name only. Staff (moderation) also see its status,
 * why it is hidden and its reports. Text is plain text (the API never sends HTML).
 *
 * @mixin RecyclingCenterReview
 */
class CenterReviewResource extends JsonResource
{
    private bool $staff = false;

    public function forStaff(): static
    {
        $this->staff = true;

        return $this;
    }

    public function toArray(Request $request): array
    {
        $first = $this->relationLoaded('user') ? Str::of((string) $this->user?->name)->trim()->before(' ')->toString() : null;

        return [
            'id' => $this->id,
            'rating' => $this->rating,
            'comment' => $this->comment,
            'author' => $first ?: 'A resident',
            'mine' => $request->user()?->id === $this->user_id,
            'reply' => $this->reply,
            'replied_at' => $this->replied_at?->toIso8601String(),
            'created_at' => $this->created_at?->toIso8601String(),
            'updated_at' => $this->updated_at?->toIso8601String(),
            'center' => $this->whenLoaded('center', fn () => $this->center ? ['id' => $this->center->id, 'name' => $this->center->name, 'center_code' => $this->center->center_code] : null),
            $this->mergeWhen($this->staff, fn () => [
                'status' => $this->status?->value,
                'hidden_reason' => $this->hidden_reason,
                'hidden_at' => $this->hidden_at?->toIso8601String(),
                'reports' => $this->whenLoaded('reports', fn () => $this->reports->map(fn ($r) => ['id' => $r->id, 'reason' => $r->reason, 'status' => $r->status?->value, 'created_at' => $r->created_at?->toIso8601String()])->values()),
            ]),
        ];
    }
}
