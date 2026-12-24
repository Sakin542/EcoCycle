<?php

namespace App\Events;

use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcastNow;
use Illuminate\Foundation\Events\Dispatchable;

/**
 * Something about a smart bin changed (STEP 14): level, status, details, overflow,
 * maintenance, problem reports or archive. Pushed on the private `smart-bins` channel
 * (smart-bins.manage or smart-bins.update-level). The snapshot holds only what any of them
 * may see (no serial numbers, notes or costs); pages reload details they show.
 */
class SmartBinChanged implements ShouldBroadcastNow
{
    use Dispatchable;

    /** @param list<string> $parts @param array<string, mixed>|null $bin */
    public function __construct(public int $binId, public array $parts, public ?array $bin) {}

    public function broadcastOn(): PrivateChannel
    {
        return new PrivateChannel('smart-bins');
    }

    public function broadcastAs(): string
    {
        return 'smart-bin.changed';
    }

    /** @return array<string, mixed> */
    public function broadcastWith(): array
    {
        return ['bin_id' => $this->binId, 'parts' => $this->parts, 'bin' => $this->bin];
    }
}
