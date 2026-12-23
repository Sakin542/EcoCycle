<?php

namespace App\Events;

use App\Models\SmartBin;
use Illuminate\Broadcasting\Channel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcastNow;
use Illuminate\Foundation\Events\Dispatchable;

/**
 * A smart bin got a new fill-level reading. Pushed on the public `recycling-map` channel,
 * so every open map moves the bin's fill level and status straight away.
 */
class SmartBinUpdated implements ShouldBroadcastNow
{
    use Dispatchable;

    public function __construct(public SmartBin $bin) {}

    public function broadcastOn(): Channel
    {
        return new Channel('recycling-map');
    }

    public function broadcastAs(): string
    {
        return 'bin.updated';
    }

    /** @return array<string, mixed> */
    public function broadcastWith(): array
    {
        return [
            'id' => 'bin-'.$this->bin->id,
            'fill_percentage' => $this->bin->current_fill_percentage,
            'status' => $this->bin->status?->value,
            'updated_at' => $this->bin->last_reading_at?->toIso8601String(),
        ];
    }
}
