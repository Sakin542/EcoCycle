<?php

namespace App\Http\Controllers\API;

use App\Enums\ListingStatus;
use App\Enums\PermissionSlug;
use App\Http\Controllers\API\Concerns\PaginatesResources;
use App\Http\Controllers\Controller;
use App\Http\Requests\Marketplace\ListingRequest;
use App\Http\Responses\ApiResponse;
use App\Models\MarketplaceListing;
use App\Models\MarketplaceListingPhoto;
use App\Models\ModerationAction;
use App\Models\Organization;
use App\Models\User;
use App\Models\UserBlock;
use App\Services\Marketplace\ListingPresenter;
use App\Services\Marketplace\ListingService;
use App\Services\Marketplace\MarketplaceAccess;
use App\Services\Marketplace\OrganizationProfiles;
use App\Services\Moderation\ModerationService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * /marketplace (STEP 20), marketplace.use: browse and search, listing detail with the reference
 * price and matches, post and manage your own listings, report, appeal, block, recycler
 * profiles. Suspended users can read, not post. Another person's draft or hidden listing = 404.
 */
class MarketplaceController extends Controller
{
    use PaginatesResources;

    private const WITH = ['photos', 'category:id,name,slug', 'item:id,name', 'organization:id,name,organization_type,status', 'center:id,name,status,verification_status,deleted_at', 'user:id,name'];

    public function __construct(private readonly ListingService $listings, private readonly ListingPresenter $present) {}

    public function me(Request $request, MarketplaceAccess $access, ModerationService $moderation): JsonResponse
    {
        $user = $request->user();
        $ids = $access->buyerIdentities($user);

        return ApiResponse::success([
            'can_post' => $user->hasPermission(PermissionSlug::MarketplaceUse) && ! $moderation->isSuspended($user),
            'suspended_until' => $moderation->suspendedUntil($user)?->toIso8601String(),
            'can_buy' => $ids['organizations']->isNotEmpty() || $ids['centers']->isNotEmpty(),
            'buy_as' => [
                'organizations' => $ids['organizations']->map(fn ($o) => ['id' => $o->id, 'name' => $o->name])->values(),
                'centers' => $ids['centers']->map(fn ($c) => ['id' => $c->id, 'name' => $c->name])->values(),
            ],
            'actions' => ModerationAction::query()->where('target_user_id', $user->id)->with('appeal')->latest('id')->limit(20)->get()
                ->map(fn ($a) => $moderation->presentAction($a, true))->values(),
            'blocked' => UserBlock::query()->where('blocker_id', $user->id)->join('users', 'users.id', '=', 'user_blocks.blocked_id')
                ->get(['users.id', 'users.name'])->map(fn ($u) => ['id' => $u->id, 'first_name' => strtok((string) $u->name, ' ') ?: 'Member'])->values(),
        ], 'Marketplace access retrieved successfully');
    }

    public function materials(): JsonResponse
    {
        return ApiResponse::success($this->listings->allowedCategories()->map(fn ($c) => ['id' => $c->id, 'name' => $c->name, 'slug' => $c->slug,
            'items' => $c->wasteItems->map(fn ($i) => ['id' => $i->id, 'name' => $i->name])->values()])->values(), 'Materials retrieved successfully');
    }

    public function index(Request $request): JsonResponse
    {
        $f = $request->validate([
            'kind' => ['nullable', 'in:sell,buy'], 'q' => ['nullable', 'string', 'max:80'], 'waste_category_id' => ['nullable', 'integer'], 'waste_item_id' => ['nullable', 'integer'],
            'grade' => ['nullable', 'in:A,B,C'], 'price_min' => ['nullable', 'regex:/^\d{1,8}(\.\d{1,2})?$/'], 'price_max' => ['nullable', 'regex:/^\d{1,8}(\.\d{1,2})?$/'],
            'quantity_min' => ['nullable', 'regex:/^\d{1,6}(\.\d{1,2})?$/'], 'division' => ['nullable', 'string', 'max:40'], 'district' => ['nullable', 'string', 'max:40'],
            'upazila' => ['nullable', 'string', 'max:60'], 'area' => ['nullable', 'string', 'max:80'], 'verified' => ['nullable', 'boolean'],
            'lat' => ['nullable', 'numeric', 'between:20,27', 'required_with:lng'], 'lng' => ['nullable', 'numeric', 'between:88,93', 'required_with:lat'], 'radius_km' => ['nullable', 'integer', 'min:1', 'max:100'],
            'sort' => ['nullable', 'in:new,price_low,price_high,quantity'], 'per_page' => ['nullable', 'integer', 'min:1', 'max:50'], 'page' => ['nullable', 'integer', 'min:1'],
        ]);
        $page = $this->listings->search($request->user(), $f);

        return $this->paginated($page, $request, fn ($l) => $this->present->present($l, $request->user()), 'Listings retrieved successfully');
    }

    public function show(Request $request, MarketplaceListing $listing): JsonResponse
    {
        $this->visible($request, $listing);
        $listing->load(self::WITH);

        return ApiResponse::success($this->present->present($listing, $request->user(), true) + [
            'matches' => $this->listings->matches($request->user(), $listing)->map(fn ($m) => $this->present->present($m, $request->user()))->values(),
        ], 'Listing retrieved successfully');
    }

    public function mine(Request $request): JsonResponse
    {
        $f = $request->validate(['status' => ['nullable', 'string', 'max:12'], 'kind' => ['nullable', 'in:sell,buy'], 'page' => ['nullable', 'integer', 'min:1']]);
        $page = MarketplaceListing::query()->where('user_id', $request->user()->id)->with(self::WITH)
            ->when($f['status'] ?? null, fn ($q, $s) => $q->where('status', $s))->when($f['kind'] ?? null, fn ($q, $k) => $q->where('kind', $k))
            ->latest('id')->paginate(20);

        return $this->paginated($page, $request, fn ($l) => $this->present->present($l, $request->user(), true), 'Your listings retrieved successfully');
    }

    public function store(ListingRequest $request): JsonResponse
    {
        $r = $this->listings->create($request->user(), $request->safe()->except('photos'), $request->file('photos', []));

        return ApiResponse::success($this->present->present($r['listing']->load(self::WITH), $request->user(), true) + [
            'check_message' => $r['check']->userMessage(), 'price_warning' => $r['price_warning'],
        ], $r['check']->needsReview() ? 'We are checking your post. It becomes visible once it is checked.' : 'Listing saved', 201);
    }

    public function update(ListingRequest $request, MarketplaceListing $listing): JsonResponse
    {
        $r = $this->listings->update($request->user(), $listing, $request->validated());

        return ApiResponse::success($this->present->present($r['listing']->load(self::WITH), $request->user(), true) + [
            'check_message' => $r['check']?->userMessage(), 'price_warning' => $r['price_warning'],
        ], $r['check']?->needsReview() ? 'We are checking your changes.' : 'Listing saved');
    }

    public function addPhoto(Request $request, MarketplaceListing $listing): JsonResponse
    {
        $request->validate(['photo' => ['required', 'file', 'max:5120']]);
        $this->listings->addPhoto($request->user(), $listing, $request->file('photo'));

        return ApiResponse::success($this->present->present($listing->refresh()->load(self::WITH), $request->user(), true), 'Photo added', 201);
    }

    public function deletePhoto(Request $request, MarketplaceListing $listing, MarketplaceListingPhoto $photo): JsonResponse
    {
        $this->listings->deletePhoto($request->user(), $listing, $photo);

        return ApiResponse::success($this->present->present($listing->refresh()->load(self::WITH), $request->user(), true), 'Photo removed');
    }

    public function action(Request $request, MarketplaceListing $listing, string $action): JsonResponse
    {
        $l = match ($action) {
            'publish', 'resume' => $this->listings->publish($request->user(), $listing),
            'pause' => $this->listings->pause($request->user(), $listing),
            'renew' => $this->listings->renew($request->user(), $listing),
            'remove' => $this->listings->remove($request->user(), $listing),
            default => abort(404),
        };

        return ApiResponse::success($this->present->present($l->refresh()->load(self::WITH), $request->user(), true),
            $l->status === ListingStatus::InReview ? 'We are checking your post.' : 'Listing updated');
    }

    public function referencePrice(Request $request): JsonResponse
    {
        $f = $request->validate(['waste_category_id' => ['required', 'integer'], 'waste_item_id' => ['nullable', 'integer'], 'grade' => ['nullable', 'in:A,B,C']]);

        return ApiResponse::success($this->listings->referencePrice((int) $f['waste_category_id'], $f['waste_item_id'] ?? null, $f['grade'] ?? null), 'Reference price');
    }

    public function report(Request $request, ModerationService $moderation): JsonResponse
    {
        $f = $request->validate(['type' => ['required', 'string', 'max:20'], 'id' => ['required', 'integer', 'min:1'],
            'reason' => ['required', 'in:'.implode(',', config('ecocycle.moderation.reasons'))], 'detail' => ['nullable', 'string', 'max:1000']]);
        $moderation->report($request->user(), $f['type'], (int) $f['id'], $f['reason'], $f['detail'] ?? null);

        return ApiResponse::success(null, 'Thank you. Our team will check it. The owner is never told who reported it.', 201);
    }

    public function appeal(Request $request, ModerationAction $action, ModerationService $moderation): JsonResponse
    {
        $f = $request->validate(['text' => ['required', 'string', 'min:10', 'max:2000']]);
        $moderation->appeal($request->user(), $action, $f['text']);

        return ApiResponse::success(null, 'Appeal sent. A staff member will look at it.', 201);
    }

    public function block(Request $request, User $user, ModerationService $moderation): JsonResponse
    {
        $moderation->block($request->user(), $user);

        return ApiResponse::success(null, 'Blocked. You will not see each other\'s posts or messages.');
    }

    public function unblock(Request $request, User $user, ModerationService $moderation): JsonResponse
    {
        $moderation->unblock($request->user(), $user);

        return ApiResponse::success(null, 'Unblocked.');
    }

    public function organization(Request $request, Organization $organization, OrganizationProfiles $profiles): JsonResponse
    {
        return ApiResponse::success($profiles->present($organization, $request->user()), 'Organization profile retrieved successfully');
    }

    /** Others see only active, not hidden listings; the owner sees their own in any state. */
    private function visible(Request $request, MarketplaceListing $l): void
    {
        $own = (int) $l->user_id === (int) $request->user()->id;
        $staff = $request->user()->hasPermission(PermissionSlug::MarketplaceModerate);
        abort_unless($own || $staff || ($l->isPublic() && ! app(ModerationService::class)->blockedBetween((int) $request->user()->id, (int) $l->user_id)), 404);
    }
}
