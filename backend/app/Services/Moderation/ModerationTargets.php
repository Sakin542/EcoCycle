<?php

namespace App\Services\Moderation;

use App\Enums\ListingStatus;
use App\Models\MarketplaceListing;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;

/**
 * STEP 20: what can be reported and how each kind is hidden, shown again or removed. Parts B and
 * C register their own kinds (offer, message, review, reuse_post, request) with register().
 *
 * @phpstan-type Target array{model: class-string<Model>, owner: callable(Model): ?int, title: callable(Model): string, hide: callable(Model): void, unhide: callable(Model): void, remove: callable(Model): void}
 */
final class ModerationTargets
{
    /** @var array<string, array<string, mixed>> */
    private static array $targets = [];

    public static function boot(): void
    {
        self::register('listing', [
            'model' => MarketplaceListing::class,
            'owner' => fn (MarketplaceListing $l) => (int) $l->user_id,
            'title' => fn (MarketplaceListing $l) => "{$l->code}: {$l->title}",
            'hide' => fn (MarketplaceListing $l) => $l->forceFill(['hidden_at' => now()])->save(),
            'unhide' => fn (MarketplaceListing $l) => $l->forceFill(['hidden_at' => null, 'status' => $l->status === ListingStatus::InReview ? ListingStatus::Active : $l->status,
                'published_at' => $l->published_at ?? now()])->save(),
            'remove' => fn (MarketplaceListing $l) => $l->forceFill(['status' => ListingStatus::Removed, 'hidden_at' => $l->hidden_at ?? now()])->save(),
        ]);
        self::register('user', [
            'model' => User::class,
            'owner' => fn (User $u) => (int) $u->id,
            'title' => fn (User $u) => $u->name,
            'hide' => fn () => null,
            'unhide' => fn () => null,
            'remove' => fn () => null,
        ]);
    }

    /** @param array<string, mixed> $target */
    public static function register(string $type, array $target): void
    {
        self::$targets[$type] = $target;
    }

    /** @return list<string> */
    public static function types(): array
    {
        if (! self::$targets) {
            self::boot();
        }

        return array_keys(self::$targets);
    }

    /** @return array<string, mixed> */
    public static function get(string $type): array
    {
        if (! self::$targets) {
            self::boot();
        }
        abort_unless(isset(self::$targets[$type]), 404);

        return self::$targets[$type];
    }

    public static function find(string $type, int $id): ?Model
    {
        $class = self::get($type)['model'];

        return $class::query()->find($id);
    }
}
