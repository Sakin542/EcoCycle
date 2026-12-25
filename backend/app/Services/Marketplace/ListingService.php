<?php

namespace App\Services\Marketplace;

use App\Enums\CatalogStatus;
use App\Enums\ListingKind;
use App\Enums\ListingStatus;
use App\Enums\Recyclability;
use App\Events\MarketplacePhotoSaved;
use App\Exceptions\ApiException;
use App\Models\Address;
use App\Models\ContentFlag;
use App\Models\MarketplaceListing;
use App\Models\MarketplaceListingPhoto;
use App\Models\OrganizationVerification;
use App\Models\User;
use App\Models\UserBlock;
use App\Models\WasteCategory;
use App\Models\WasteItem;
use App\Services\Moderation\TextCheck;
use App\Services\Moderation\TextCheckService;
use App\Services\WasteBank\MaterialPriceService;
use App\Support\CleanImage;
use App\Support\GeoDistance;
use App\Support\ImageHash;
use App\Support\Money;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Filesystem\FilesystemAdapter;
use Illuminate\Http\UploadedFile;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;

/**
 * STEP 20 Part A: listings. A sell listing is material for sale (every active user); a buy
 * listing is a buyer request (verified recyclers and centers only).
 *
 * - Only recyclable, active materials; no hazardous, medical or e-waste here.
 * - Up to 6 photos, cleaned with CleanImage and stored privately; a sell listing needs one to go live.
 * - The grade is the seller's estimate, not an official Step 18 grade.
 * - Today's Step 19 price is shown as a reference; a price more than 50 % away is warned about,
 *   never blocked.
 * - The "Automatic text check" runs on the title and description: block = refused with a simple
 *   message; review = in_review ("We are checking your post"); a failing check = review.
 * - A listing runs 30 days; the owner renews it.
 * - Only the area and a location rounded to about 1 km leave the API.
 */
class ListingService
{
    public const DISK = 'local';

    public function __construct(
        private readonly MarketplaceAccess $access,
        private readonly TextCheckService $text,
        private readonly MaterialPriceService $prices,
        private readonly MarketplaceNotifier $notify,
    ) {}

    /** Categories that may be traded: active, recyclable or conditionally recyclable (plastic), not blocked (hazardous, medical, e-waste, ...). */
    public function allowedCategories(): Collection
    {
        return WasteCategory::query()->where('status', CatalogStatus::Active->value)->whereIn('recyclable', [Recyclability::Yes->value, Recyclability::Conditional->value])
            ->whereNotIn('slug', (array) config('ecocycle.marketplace.blocked_category_slugs'))->orderBy('sort_order')->orderBy('name')
            ->with(['wasteItems' => fn ($q) => $q->where('status', CatalogStatus::Active->value)->orderBy('name')])->get();
    }

    /**
     * @param  array<string, mixed>  $data
     * @param  list<UploadedFile>  $photos
     * @return array{listing: MarketplaceListing, check: TextCheck, price_warning: ?array<string, mixed>}
     */
    public function create(User $user, array $data, array $photos = []): array
    {
        $this->access->assertCanPost($user);
        $kind = ListingKind::from($data['kind']);
        $buyer = $kind === ListingKind::Buy ? $this->access->assertBuyer($user, $data['organization_id'] ?? null, $data['recycling_center_id'] ?? null) : ['organization_id' => null, 'recycling_center_id' => null];
        $fields = $this->fields($user, $data, true);
        $publish = (bool) ($data['publish'] ?? true);
        if ($kind === ListingKind::Sell && $publish && ! $photos) {
            throw ValidationException::withMessages(['photos' => 'Add at least one photo of the material.']);
        }
        if (count($photos) > (int) config('ecocycle.marketplace.max_photos', 6)) {
            throw ValidationException::withMessages(['photos' => 'At most '.config('ecocycle.marketplace.max_photos').' photos.']);
        }
        $cleaned = array_map(fn (UploadedFile $f) => CleanImage::from($f, 'photos', (int) config('ecocycle.marketplace.max_photo_kb')), $photos);
        // The check reads the text as typed (before tags are removed), so a script is seen.
        $raw = trim((string) ($data['title'] ?? '').' '.(string) ($data['description'] ?? ''));
        $check = $this->text->check($raw, ['kind' => 'listing', 'user_id' => $user->id]);
        if ($check->blocked()) {
            // Saved for the rule statistics (no flag: nothing was posted), then refused.
            $this->text->record($check, 'listing_attempt', 0, $user->id, 'listing', $fields['title'].' '.($fields['description'] ?? ''), null, false);
            throw ValidationException::withMessages(['description' => $check->userMessage()]);
        }

        $listing = DB::transaction(function () use ($user, $kind, $buyer, $fields, $publish, $check, $cleaned) {
            $l = new MarketplaceListing;
            $l->forceFill($fields + $buyer + [
                'code' => $this->code(), 'kind' => $kind, 'user_id' => $user->id, 'remaining_kg' => $fields['quantity_kg'],
                'status' => ! $publish ? ListingStatus::Draft : ($check->needsReview() ? ListingStatus::InReview : ListingStatus::Active),
                'published_at' => $publish && ! $check->needsReview() ? now() : null,
            ])->save();
            foreach ($cleaned as $i => $img) {
                $this->savePhoto($l, $img, $i);
            }

            return $l;
        });
        $this->text->record($check, 'listing', $listing->id, $user->id, 'listing', $fields['title'].' '.($fields['description'] ?? ''));

        return ['listing' => $listing->refresh(), 'check' => $check, 'price_warning' => $this->priceWarning($listing)];
    }

    /** @param array<string, mixed> $data @return array{listing: MarketplaceListing, check: ?TextCheck, price_warning: ?array<string, mixed>} */
    public function update(User $user, MarketplaceListing $listing, array $data): array
    {
        $this->assertOwner($user, $listing);
        $this->access->assertCanPost($user);
        if (in_array($listing->status, [ListingStatus::Removed, ListingStatus::SoldOut], true)) {
            throw new ApiException('This listing can no longer be changed.', 409);
        }
        $fields = $this->fields($user, $data + [
            'waste_category_id' => $listing->waste_category_id, 'waste_item_id' => $listing->waste_item_id, 'title' => $listing->title,
            'quantity_kg' => (string) $listing->quantity_kg, 'division' => $listing->division, 'district' => $listing->district,
        ], false, $listing);
        $check = null;
        $textChanged = (isset($data['title']) && $data['title'] !== $listing->title) || (array_key_exists('description', $data) && $data['description'] !== $listing->description);
        if ($textChanged) {
            $check = $this->text->check(trim((string) ($data['title'] ?? $listing->title).' '.(string) ($data['description'] ?? $listing->description)), ['kind' => 'listing', 'user_id' => $user->id]);
            if ($check->blocked()) {
                $this->text->record($check, 'listing_attempt', $listing->id, $user->id, 'listing', $fields['title'].' '.($fields['description'] ?? ''), null, false);
                throw ValidationException::withMessages(['description' => $check->userMessage()]);
            }
        }
        DB::transaction(function () use ($listing, $fields, $check) {
            $l = MarketplaceListing::query()->lockForUpdate()->findOrFail($listing->id);
            $sold = bcsub((string) $l->quantity_kg, (string) $l->remaining_kg, 2);
            if (bccomp($fields['quantity_kg'], $sold, 2) < 0) {
                throw ValidationException::withMessages(['quantity_kg' => "{$sold} kg are already in orders: the quantity cannot be smaller."]);
            }
            $fields['remaining_kg'] = bcsub($fields['quantity_kg'], $sold, 2);
            if ($check?->needsReview() && $l->status === ListingStatus::Active) {
                $fields['status'] = ListingStatus::InReview;
            }
            $l->forceFill($fields)->save();
        });
        if ($check) {
            $this->text->record($check, 'listing', $listing->id, $user->id, 'listing', $fields['title'].' '.($fields['description'] ?? ''));
        }
        $listing->refresh();

        return ['listing' => $listing, 'check' => $check, 'price_warning' => $this->priceWarning($listing)];
    }

    public function addPhoto(User $user, MarketplaceListing $listing, UploadedFile $file): MarketplaceListingPhoto
    {
        $this->assertOwner($user, $listing);
        $this->access->assertCanPost($user);
        if ($listing->photos()->count() >= (int) config('ecocycle.marketplace.max_photos', 6)) {
            throw ValidationException::withMessages(['photo' => 'At most '.config('ecocycle.marketplace.max_photos').' photos.']);
        }

        return $this->savePhoto($listing, CleanImage::from($file, 'photo', (int) config('ecocycle.marketplace.max_photo_kb')), (int) $listing->photos()->max('position') + 1);
    }

    public function deletePhoto(User $user, MarketplaceListing $listing, MarketplaceListingPhoto $photo): void
    {
        $this->assertOwner($user, $listing);
        abort_unless((int) $photo->marketplace_listing_id === $listing->id, 404);
        if ($listing->kind === ListingKind::Sell && $listing->status === ListingStatus::Active && $listing->photos()->count() <= 1) {
            throw new ApiException('A listing for sale needs at least one photo. Add another first.', 422);
        }
        Storage::disk(self::DISK)->delete($photo->path);
        $photo->delete();
    }

    /** Draft or paused -> live (or in review if the text check wants it). */
    public function publish(User $user, MarketplaceListing $listing): MarketplaceListing
    {
        $this->assertOwner($user, $listing);
        $this->access->assertCanPost($user);
        if (! in_array($listing->status, [ListingStatus::Draft, ListingStatus::Paused], true)) {
            throw new ApiException('Only a draft or paused listing can be published.', 409);
        }
        if ($listing->kind === ListingKind::Sell && $listing->photos()->count() === 0) {
            throw ValidationException::withMessages(['photos' => 'Add at least one photo of the material.']);
        }
        if ($listing->kind === ListingKind::Buy) {
            $this->access->assertBuyer($user, $listing->organization_id, $listing->recycling_center_id);
        }
        $review = ContentFlag::query()->where('flaggable_type', 'listing')->where('flaggable_id', $listing->id)->where('status', 'open')->exists();
        $listing->forceFill(['status' => $review ? ListingStatus::InReview : ListingStatus::Active, 'published_at' => $listing->published_at ?? now()])->save();

        return $listing;
    }

    public function pause(User $user, MarketplaceListing $listing): MarketplaceListing
    {
        $this->assertOwner($user, $listing);
        if ($listing->status !== ListingStatus::Active) {
            throw new ApiException('Only an active listing can be paused.', 409);
        }
        $listing->forceFill(['status' => ListingStatus::Paused])->save();

        return $listing;
    }

    /** Another 30 days for an expired (or soon ending) listing. */
    public function renew(User $user, MarketplaceListing $listing): MarketplaceListing
    {
        $this->assertOwner($user, $listing);
        $this->access->assertCanPost($user);
        if (! in_array($listing->status, [ListingStatus::Active, ListingStatus::Expired, ListingStatus::Paused], true)) {
            throw new ApiException('This listing cannot be renewed.', 409);
        }
        if (bccomp((string) $listing->remaining_kg, '0', 2) <= 0) {
            throw new ApiException('Nothing is left to sell.', 409);
        }
        $until = CarbonImmutable::now(config('ecocycle.marketplace.timezone'))->addDays((int) config('ecocycle.marketplace.listing_days', 30))->toDateString();
        $listing->forceFill(['available_until' => $until, 'status' => $listing->status === ListingStatus::Expired ? ListingStatus::Active : $listing->status,
            'renewals' => $listing->renewals + 1])->save();

        return $listing;
    }

    public function remove(User $user, MarketplaceListing $listing): MarketplaceListing
    {
        $this->assertOwner($user, $listing);
        $listing->forceFill(['status' => ListingStatus::Removed, 'status_reason' => 'Removed by the owner.'])->save();

        return $listing;
    }

    /** Daily: listings past their date expire; the owner gets a renew link. Twice changes nothing. */
    public function expireDue(): int
    {
        $today = CarbonImmutable::now(config('ecocycle.marketplace.timezone'))->toDateString();
        $n = 0;
        MarketplaceListing::query()->whereIn('status', [ListingStatus::Active->value, ListingStatus::Paused->value, ListingStatus::InReview->value])
            ->whereDate('available_until', '<', $today)->get()
            ->each(function (MarketplaceListing $l) use (&$n) {
                $l->forceFill(['status' => ListingStatus::Expired])->save();
                $this->notify->send($l->user, "listing:{$l->id}:expired:{$l->renewals}", "{$l->code} expired", 'Your listing ended after 30 days. Renew it to show it again.',
                    "/dashboard/marketplace/listings/{$l->id}", 'marketplace_listing');
                $n++;
            });

        return $n;
    }

    /**
     * Search active, visible listings.
     *
     * @param  array<string, mixed>  $f  kind, q, waste_category_id, waste_item_id, grade, price_min, price_max, quantity_min, division, district, upazila, area, verified, lat, lng, radius_km, sort
     */
    public function search(?User $viewer, array $f): LengthAwarePaginator
    {
        $q = $this->publicQuery($viewer)->where('kind', $f['kind'] ?? ListingKind::Sell->value)
            ->with(['photos', 'category:id,name,slug', 'item:id,name', 'organization:id,name,organization_type,status', 'center:id,name,status,verification_status,deleted_at', 'user:id,name'])
            ->when($f['q'] ?? null, fn ($q, $t) => $q->where(fn ($q) => $q->where('title', 'like', '%'.addcslashes($t, '%_').'%')->orWhere('description', 'like', '%'.addcslashes($t, '%_').'%')))
            ->when($f['waste_category_id'] ?? null, fn ($q, $v) => $q->where('waste_category_id', $v))
            ->when($f['waste_item_id'] ?? null, fn ($q, $v) => $q->where('waste_item_id', $v))
            ->when($f['grade'] ?? null, fn ($q, $v) => $q->where('expected_grade', $v))
            ->when(isset($f['price_min']) && $f['price_min'] !== '', fn ($q) => $q->where('price_per_kg', '>=', Money::parse((string) $f['price_min'])))
            ->when(isset($f['price_max']) && $f['price_max'] !== '', fn ($q) => $q->where('price_per_kg', '<=', Money::parse((string) $f['price_max'])))
            ->when(isset($f['quantity_min']) && $f['quantity_min'] !== '', fn ($q) => $q->where('remaining_kg', '>=', Money::parse((string) $f['quantity_min'])))
            ->when($f['division'] ?? null, fn ($q, $v) => $q->where('division', $v))
            ->when($f['district'] ?? null, fn ($q, $v) => $q->where('district', $v))
            ->when($f['upazila'] ?? null, fn ($q, $v) => $q->where('upazila', $v))
            ->when($f['area'] ?? null, fn ($q, $v) => $q->where('area', 'like', '%'.addcslashes($v, '%_').'%'));
        if (! empty($f['verified'])) {
            $orgIds = OrganizationVerification::query()->where('status', 'approved')
                ->where(fn ($q) => $q->whereNull('expires_on')->orWhereDate('expires_on', '>=', now(config('ecocycle.marketplace.timezone'))->toDateString()))->pluck('organization_id');
            $q->where(fn ($q) => $q->whereIn('organization_id', $orgIds)->orWhereHas('center', fn ($c) => $c->publicVisible()));
        }
        $near = isset($f['lat'], $f['lng']) && $f['lat'] !== null && $f['lng'] !== null;
        if ($near) {
            // A box (1 km wider for the rounding) on the server; distances below use the rounded point.
            [$dLat, $dLng] = GeoDistance::box((float) $f['lat'], ((float) ($f['radius_km'] ?? 25) + 1) * 1000);
            $q->whereNotNull('latitude')->whereBetween('latitude', [(float) $f['lat'] - $dLat, (float) $f['lat'] + $dLat])
                ->whereBetween('longitude', [(float) $f['lng'] - $dLng, (float) $f['lng'] + $dLng]);
        }
        $sort = $f['sort'] ?? 'new';
        match ($sort) {
            'price_low' => $q->orderByRaw('price_per_kg IS NULL, price_per_kg ASC'),
            'price_high' => $q->orderByRaw('price_per_kg IS NULL, price_per_kg DESC'),
            'quantity' => $q->orderByDesc('remaining_kg'),
            default => $q->orderByDesc('published_at')->orderByDesc('id'),
        };
        $page = $q->paginate((int) ($f['per_page'] ?? 20));
        if ($near) {
            // Distances use the ROUNDED public location, so they never reveal the exact place.
            $page->setCollection($page->getCollection()->map(function (MarketplaceListing $l) use ($f) {
                $p = $this->publicPoint($l);
                $l->setAttribute('distance_km', $p ? round(GeoDistance::meters((float) $f['lat'], (float) $f['lng'], $p[0], $p[1]) / 1000, 1) : null);

                return $l;
            })->filter(fn ($l) => ($l->getAttributes()['distance_km'] ?? null) === null || $l->getAttributes()['distance_km'] <= (float) ($f['radius_km'] ?? 25))
                ->sortBy(fn ($l) => $l->getAttributes()['distance_km'] ?? INF)->values());
        }

        return $page;
    }

    /** Buyer requests for a sell listing, or sell listings for a buyer request. */
    public function matches(?User $viewer, MarketplaceListing $l, int $limit = 6): Collection
    {
        $other = $l->kind === ListingKind::Sell ? ListingKind::Buy : ListingKind::Sell;

        return $this->publicQuery($viewer)->where('kind', $other->value)->where('waste_category_id', $l->waste_category_id)->whereKeyNot($l->id)
            ->where('user_id', '!=', $l->user_id)
            ->when($l->waste_item_id, fn ($q) => $q->where(fn ($q) => $q->whereNull('waste_item_id')->orWhere('waste_item_id', $l->waste_item_id)))
            ->with(['photos', 'category:id,name,slug', 'item:id,name', 'organization:id,name,organization_type,status', 'center:id,name,status,verification_status,deleted_at', 'user:id,name'])
            ->orderByRaw('district = ? DESC', [$l->district])->orderByDesc('published_at')->limit($limit)->get();
    }

    /** Active, not hidden, not from someone the viewer blocked or who blocked the viewer. @return Builder<MarketplaceListing> */
    public function publicQuery(?User $viewer): Builder
    {
        return MarketplaceListing::query()->where('status', ListingStatus::Active->value)->whereNull('hidden_at')
            ->when($viewer, function ($q) use ($viewer) {
                $blocked = UserBlock::query()->where('blocker_id', $viewer->id)->pluck('blocked_id')
                    ->merge(UserBlock::query()->where('blocked_id', $viewer->id)->pluck('blocker_id'))->unique()->all();
                $q->when($blocked, fn ($q) => $q->whereNotIn('user_id', $blocked));
            });
    }

    /** Today's Step 19 price for the material as a reference (an estimate). @return array<string, mixed>|null */
    public function referencePrice(int $categoryId, ?int $itemId, ?string $grade): ?array
    {
        $p = $this->prices->resolve($categoryId, $itemId, null, $grade ?: 'B', $this->prices->today());

        return $p ? ['price_per_kg' => (string) $p->price_per_kg, 'grade' => $p->grade, 'is_sample' => $p->source === 'sample',
            'note' => 'Today\'s EcoCycle center price for grade '.$p->grade.', as a reference only.'] : null;
    }

    /** @return array<string, mixed>|null */
    public function priceWarning(MarketplaceListing $l): ?array
    {
        if ($l->price_per_kg === null) {
            return null;
        }
        $ref = $this->referencePrice((int) $l->waste_category_id, $l->waste_item_id ? (int) $l->waste_item_id : null, $l->expected_grade);
        if (! $ref) {
            return null;
        }
        $change = Money::changePercent($ref['price_per_kg'], (string) $l->price_per_kg);
        if ($change === null || bccomp(Money::abs($change), (string) config('ecocycle.marketplace.price_warn_percent', 50), 2) <= 0) {
            return null;
        }

        return ['message' => "This price is {$change} % away from today's reference price ({$ref['price_per_kg']} BDT/kg). Please check it.", 'change_percent' => $change, 'reference' => $ref['price_per_kg']];
    }

    /** The rounded public point (about 1 km). @return array{0: float, 1: float}|null */
    public function publicPoint(MarketplaceListing $l): ?array
    {
        $lat = $l->getRawOriginal('latitude');
        $lng = $l->getRawOriginal('longitude');
        if ($lat === null || $lng === null) {
            return null;
        }
        $d = (int) config('ecocycle.marketplace.public_location_decimals', 2);

        return [round((float) $lat, $d), round((float) $lng, $d)];
    }

    /** @return list<array{id: int, url: ?string}> */
    public function photoLinks(MarketplaceListing $l): array
    {
        /** @var FilesystemAdapter $disk */
        $disk = Storage::disk(self::DISK);

        return $l->photos->map(fn (MarketplaceListingPhoto $p) => ['id' => $p->id, 'url' => $disk->exists($p->path) ? $disk->temporaryUrl($p->path, now()->addMinutes(30)) : null])->all();
    }

    public function assertOwner(User $user, MarketplaceListing $l): void
    {
        abort_unless((int) $l->user_id === (int) $user->id, 404);
    }

    // ------------------------------------------------------------------------------------------

    /** @param array<string, mixed> $d @return array<string, mixed> */
    private function fields(User $user, array $d, bool $creating, ?MarketplaceListing $l = null): array
    {
        $cat = WasteCategory::query()->find((int) ($d['waste_category_id'] ?? 0));
        if (! $cat || ! $this->allowedCategories()->contains('id', $cat->id)) {
            throw ValidationException::withMessages(['waste_category_id' => 'This material cannot be traded on the marketplace. Hazardous, medical and e-waste have their own steps.']);
        }
        $itemId = ! empty($d['waste_item_id']) ? (int) $d['waste_item_id'] : null;
        if ($itemId && ! WasteItem::query()->whereKey($itemId)->where('waste_category_id', $cat->id)->where('status', CatalogStatus::Active->value)->exists()) {
            throw ValidationException::withMessages(['waste_item_id' => 'Choose an item of this material.']);
        }
        try {
            $qty = Money::parse((string) $d['quantity_kg'], 2, false, 6);
            $min = isset($d['minimum_kg']) && $d['minimum_kg'] !== '' && $d['minimum_kg'] !== null ? Money::parse((string) $d['minimum_kg'], 2, false, 6) : ($l?->minimum_kg !== null && ! array_key_exists('minimum_kg', $d) ? (string) $l->minimum_kg : null);
            $price = array_key_exists('price_per_kg', $d) ? ($d['price_per_kg'] !== null && $d['price_per_kg'] !== '' ? Money::parse((string) $d['price_per_kg'], 2, false, 8) : null) : ($l?->price_per_kg !== null ? (string) $l->price_per_kg : null);
        } catch (InvalidArgumentException) {
            throw ValidationException::withMessages(['quantity_kg' => 'Enter kg and prices as numbers with at most 2 decimals.']);
        }
        if (Money::isZero($qty)) {
            throw ValidationException::withMessages(['quantity_kg' => 'The quantity must be more than 0 kg.']);
        }
        if ($min !== null && bccomp($min, $qty, 2) > 0) {
            throw ValidationException::withMessages(['minimum_kg' => 'The minimum cannot be more than the quantity.']);
        }
        if ($price !== null && Money::isZero($price)) {
            throw ValidationException::withMessages(['price_per_kg' => 'Leave the price empty for offers, or enter more than 0.']);
        }
        $loc = ['division' => $d['division'] ?? $l?->division, 'district' => $d['district'] ?? $l?->district, 'upazila' => $d['upazila'] ?? $l?->upazila, 'area' => $d['area'] ?? $l?->area,
            'latitude' => $l?->getRawOriginal('latitude'), 'longitude' => $l?->getRawOriginal('longitude')];
        if (! empty($d['address_id'])) {
            $a = Address::query()->whereKey((int) $d['address_id'])->where('user_id', $user->id)->firstOrFail();
            $loc = ['division' => $a->division, 'district' => $a->district, 'upazila' => $a->upazila, 'area' => $a->area, 'latitude' => $a->latitude, 'longitude' => $a->longitude];
        } elseif (isset($d['latitude'], $d['longitude'])) {
            $loc['latitude'] = (float) $d['latitude'];
            $loc['longitude'] = (float) $d['longitude'];
        }
        if (! $loc['division'] || ! $loc['district']) {
            throw ValidationException::withMessages(['district' => 'Choose the division and district (or one of your addresses).']);
        }
        $today = CarbonImmutable::now(config('ecocycle.marketplace.timezone'));
        $until = $d['available_until'] ?? ($creating ? $today->addDays((int) config('ecocycle.marketplace.listing_days', 30))->toDateString() : $l?->available_until?->toDateString());
        if ($until && ($until < $today->toDateString() || $until > $today->addDays((int) config('ecocycle.marketplace.listing_days', 30))->toDateString())) {
            throw ValidationException::withMessages(['available_until' => 'Choose a date within the next '.config('ecocycle.marketplace.listing_days').' days.']);
        }

        return [
            'waste_category_id' => $cat->id, 'waste_item_id' => $itemId,
            'expected_grade' => array_key_exists('expected_grade', $d) ? ($d['expected_grade'] ?: null) : $l?->expected_grade,
            'title' => mb_substr(trim(strip_tags((string) $d['title'])), 0, 120),
            'description' => array_key_exists('description', $d) ? ($d['description'] !== null ? mb_substr(trim(strip_tags((string) $d['description'])), 0, 2000) : null) : $l?->description,
            'quantity_kg' => $qty, 'minimum_kg' => $min, 'price_per_kg' => $price,
            'negotiable' => array_key_exists('negotiable', $d) ? (bool) $d['negotiable'] : ($l?->negotiable ?? true),
            'division' => mb_substr((string) $loc['division'], 0, 40), 'district' => mb_substr((string) $loc['district'], 0, 40),
            'upazila' => $loc['upazila'] ? mb_substr((string) $loc['upazila'], 0, 60) : null, 'area' => $loc['area'] ? mb_substr(strip_tags((string) $loc['area']), 0, 120) : null,
            'latitude' => $loc['latitude'], 'longitude' => $loc['longitude'], 'available_until' => $until,
        ];
    }

    /** @param array{0: string, 1: string} $img cleaned bytes and extension (CleanImage::from) */
    private function savePhoto(MarketplaceListing $l, array $img, int $position): MarketplaceListingPhoto
    {
        [$bytes, $ext] = $img;
        $path = "marketplace/listings/{$l->id}/".Str::random(32).'.'.$ext;
        Storage::disk(self::DISK)->put($path, $bytes);
        $p = new MarketplaceListingPhoto;
        $p->forceFill(['marketplace_listing_id' => $l->id, 'path' => $path, 'position' => $position, 'phash' => ImageHash::dhash($bytes)])->save();
        MarketplacePhotoSaved::dispatch('listing', $p->id);

        return $p;
    }

    private function code(): string
    {
        do {
            $code = 'MK-'.strtoupper(substr(bin2hex(random_bytes(4)), 0, 7));
        } while (MarketplaceListing::query()->where('code', $code)->exists());

        return $code;
    }
}
