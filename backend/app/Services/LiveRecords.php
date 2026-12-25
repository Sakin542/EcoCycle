<?php

namespace App\Services;

use App\Enums\PermissionSlug;
use App\Events\RecordChanged;
use App\Models\CleanupAssignment;
use App\Models\Collection as CollectionRun;
use App\Models\CollectionRequest;
use App\Models\Collector;
use App\Models\MaterialPrice;
use App\Models\MissedPickupReport;
use App\Models\RecurringPickupSchedule;
use App\Models\RecyclingCenter;
use App\Models\RecyclingCenterHour;
use App\Models\RecyclingCenterMaterial;
use App\Models\RecyclingCenterReview;
use App\Models\RecyclingCenterSpecialHour;
use App\Models\RecyclingItemPhoto;
use App\Models\RecyclingItemPhotoAnalysis;
use App\Models\RecyclingSubmission;
use App\Models\RecyclingSubmissionItem;
use App\Models\RecyclingTransaction;
use App\Models\WasteReport;
use App\Models\WasteReportImage;
use App\Models\WasteReportImageAnalysis;
use App\Services\Marketplace\MarketplaceLive;
use App\Services\WasteBank\WasteBankLive;
use Illuminate\Support\Facades\DB;

/**
 * Real-time pages for pickups, waste reports, cleanups and collectors. Model events call
 * touched(); after the transaction commits (never for a rolled-back change) one
 * `record.changed` per record goes to the topic's staff channel and to the people involved.
 * A WebSocket server that is down never breaks the request.
 */
class LiveRecords
{
    /** Who may join live.{topic}. */
    public const TOPICS = [
        'pickups' => [PermissionSlug::PickupsManage],
        'waste-reports' => [PermissionSlug::WasteReportsManage, PermissionSlug::WasteReportsVerify],
        'cleanups' => [PermissionSlug::CleanupsManage],
        'collectors' => [PermissionSlug::PickupsManage],
        // STEP 15: resident bin reports (staff review page); residents hear theirs on users.{id}.
        'bin-reports' => [PermissionSlug::SmartBinsManage],
        // STEP 15: the residents' public bin map (only { topic, id }: no levels).
        'public-bins' => [PermissionSlug::SmartBinsReport],
        // STEP 17: recycling centers. Staff pages; and the public list / detail for every signed-in
        // role (profile.manage). The manager hears about their centers on users.{id}.
        'recycling-centers' => [PermissionSlug::RecyclingCentersManage],
        'centers' => [PermissionSlug::ProfileManage],
        // STEP 18: recycling submissions. Admin pages; the resident and the center manager hear
        // about their own on users.{id}.
        'recycling-submissions' => [PermissionSlug::RecyclingCentersManage],
        // STEP 19: the price list for everyone signed in; the admin waste bank pages. Residents hear
        // about their own account, deposits, payouts and statements on users.{id}; a center manager
        // hears about cash payouts at their centers there too.
        'material-prices' => [PermissionSlug::ProfileManage],
        'waste-bank' => [PermissionSlug::WasteBankManage],
        // STEP 20: marketplace listings (everyone using it), the moderation queue (staff). Owners hear
        // about their own listings, offers, orders and chats on users.{id}.
        'marketplace' => [PermissionSlug::MarketplaceUse],
        'moderation' => [PermissionSlug::MarketplaceModerate],
    ];

    /** @var array<string, array{topic: string, id: int, users: array<int, true>}> */
    private array $pending = [];

    private bool $scheduled = false;

    /** Hooks every model a live page shows. Called once from AppServiceProvider. */
    public static function register(): void
    {
        $live = fn () => app(self::class);

        foreach (['saved', 'deleted'] as $on) {
            CollectionRequest::$on(fn (CollectionRequest $r) => $live()->touched('pickups', $r->id, [$r->user_id, ...self::collectorUsers($r->id)]));
            CollectionRun::$on(fn (CollectionRun $c) => $live()->touched('pickups', (int) $c->collection_request_id,
                [CollectionRequest::withTrashed()->whereKey($c->collection_request_id)->value('user_id'), ...self::collectorUserIds([$c->collector_id, $c->getOriginal('collector_id')])]));
            MissedPickupReport::$on(fn (MissedPickupReport $m) => $live()->touched('pickups', (int) $m->collection_request_id, [$m->user_id]));
            RecurringPickupSchedule::$on(fn (RecurringPickupSchedule $s) => $live()->touched('pickups', $s->id, [$s->user_id]));
            WasteReport::$on(fn (WasteReport $r) => $live()->touched('waste-reports', $r->id, [$r->user_id, $r->assigned_to]));
            WasteReportImage::$on(fn (WasteReportImage $i) => $live()->touched('waste-reports', (int) $i->waste_report_id, [WasteReport::withTrashed()->whereKey($i->waste_report_id)->value('user_id')]));
            CleanupAssignment::$on(fn (CleanupAssignment $a) => $live()->touched('cleanups', $a->id, [$a->collector_id, $a->getOriginal('collector_id')]));
            Collector::$on(fn (Collector $c) => $live()->touched('collectors', $c->id, [$c->user_id]));
        }
        // STEP 17: recycling centers, their records, materials, hours and reviews.
        $center = function (?int $centerId, array $users = []) use ($live) {
            if (! $centerId) {
                return;
            }
            $manager = RecyclingCenter::withTrashed()->whereKey($centerId)->value('manager_id');
            $live()->touched('recycling-centers', $centerId, [$manager, ...$users]);
            $live()->touched('centers', $centerId);
        };
        foreach (['saved', 'deleted'] as $on) {
            RecyclingCenter::$on(fn (RecyclingCenter $c) => $center($c->id, [$c->getOriginal('manager_id')]));
            RecyclingTransaction::$on(fn (RecyclingTransaction $t) => $center((int) $t->recycling_center_id));
            RecyclingCenterMaterial::$on(fn (RecyclingCenterMaterial $m) => $center((int) $m->recycling_center_id));
            RecyclingCenterHour::$on(fn (RecyclingCenterHour $h) => $center((int) $h->recycling_center_id));
            RecyclingCenterSpecialHour::$on(fn (RecyclingCenterSpecialHour $h) => $center((int) $h->recycling_center_id));
            RecyclingCenterReview::$on(fn (RecyclingCenterReview $r) => $center((int) $r->recycling_center_id, [$r->user_id]));
        }
        RecyclingCenter::restored(fn (RecyclingCenter $c) => $center($c->id));
        // STEP 18: a submission, its materials, photos and photo checks.
        $submission = function (?int $id) use ($live) {
            if (! $id) {
                return;
            }
            $row = RecyclingSubmission::query()->whereKey($id)->first(['id', 'user_id', 'recycling_center_id']);
            if (! $row) {
                return;
            }
            $manager = RecyclingCenter::withTrashed()->whereKey($row->recycling_center_id)->value('manager_id');
            $live()->touched('recycling-submissions', $row->id, [$row->user_id, $manager]);
        };
        $itemSubmission = fn (?int $itemId) => $itemId ? RecyclingSubmissionItem::query()->whereKey($itemId)->value('recycling_submission_id') : null;
        RecyclingSubmission::saved(fn (RecyclingSubmission $s) => $submission($s->id));
        foreach (['saved', 'deleted'] as $on) {
            RecyclingSubmissionItem::$on(fn (RecyclingSubmissionItem $i) => $submission((int) $i->recycling_submission_id));
            RecyclingItemPhoto::$on(fn (RecyclingItemPhoto $p) => $submission($itemSubmission((int) $p->recycling_submission_item_id)));
        }
        RecyclingItemPhotoAnalysis::saved(fn (RecyclingItemPhotoAnalysis $a) => $submission($itemSubmission(RecyclingItemPhoto::query()->whereKey($a->recycling_item_photo_id)->value('recycling_submission_item_id'))));

        // STEP 19: prices (everyone), and every waste bank record (its owner, the admins, and for
        // cash payouts the center manager).
        MaterialPrice::saved(fn (MaterialPrice $p) => $live()->touched('material-prices', $p->id, [$p->created_by]));
        WasteBankLive::register($live);
        MarketplaceLive::register($live);

        // A pickup that was just collected shows up in every manager's "Incoming waste" at once.
        CollectionRun::saved(function (CollectionRun $c) use ($live) {
            if (! $c->wasChanged('collection_status') && ! $c->wasRecentlyCreated) {
                return;
            }
            $managers = RecyclingCenter::query()->whereNotNull('manager_id')->where('verification_status', 'verified')->pluck('manager_id')->unique()->all();
            if ($managers) {
                $live()->touched('recycling-centers', 0, $managers);
            }
        });

        // AI photo analysis finishes in a queued job: the report page updates when it is done.
        WasteReportImageAnalysis::saved(function (WasteReportImageAnalysis $a) use ($live) {
            $reportId = WasteReportImage::query()->whereKey($a->waste_report_image_id)->value('waste_report_id');
            $live()->touched('waste-reports', (int) $reportId, [WasteReport::withTrashed()->whereKey($reportId)->value('user_id')]);
        });
    }

    /** @param list<int|string|null> $userIds */
    public function touched(string $topic, int $id, array $userIds = []): void
    {
        $key = "{$topic}:{$id}";
        $this->pending[$key] ??= ['topic' => $topic, 'id' => $id, 'users' => []];
        foreach ($userIds as $u) {
            if ($u) {
                $this->pending[$key]['users'][(int) $u] = true;
            }
        }
        if (! $this->scheduled) {
            $this->scheduled = true;
            DB::afterCommit(fn () => $this->flush());
        }
    }

    public function flush(): void
    {
        $pending = $this->pending;
        $this->pending = [];
        $this->scheduled = false;
        foreach ($pending as $p) {
            rescue(fn () => event(new RecordChanged($p['topic'], $p['id'], array_keys($p['users']))));
        }
    }

    /** User ids of the collectors on a request's runs. @return list<int> */
    private static function collectorUsers(int $requestId): array
    {
        return self::collectorUserIds(CollectionRun::query()->where('collection_request_id', $requestId)->pluck('collector_id')->all());
    }

    /** @param list<mixed> $collectorIds @return list<int> */
    private static function collectorUserIds(array $collectorIds): array
    {
        $ids = array_values(array_filter(array_unique($collectorIds)));

        return $ids ? Collector::withTrashed()->whereKey($ids)->pluck('user_id')->map(fn ($u) => (int) $u)->all() : [];
    }
}
