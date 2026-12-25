<?php

namespace App\Services\Moderation;

use App\Models\MarketplaceListing;
use App\Models\User;
use App\Services\Marketplace\ListingPresenter;
use Illuminate\Database\Eloquent\Model;

/** STEP 20: what staff see of a reported thing in the moderation queue. Parts B and C add their kinds. */
class ModerationContent
{
    /** @var array<string, callable(Model): array<string, mixed>> */
    private static array $presenters = [];

    public static function register(string $type, callable $present): void
    {
        self::$presenters[$type] = $present;
    }

    /** @return array<string, mixed> */
    public function present(string $type, Model $target): array
    {
        if (isset(self::$presenters[$type])) {
            return (self::$presenters[$type])($target);
        }

        return match (true) {
            $target instanceof MarketplaceListing => app(ListingPresenter::class)->present($target->load(['photos', 'category', 'item', 'organization', 'center', 'user']), null, true),
            $target instanceof User => ['name' => $target->name, 'joined' => $target->created_at?->toDateString()],
            default => ['id' => $target->getKey()],
        };
    }
}
