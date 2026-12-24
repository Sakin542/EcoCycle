<?php

namespace App\Http\Controllers\API\Admin;

use App\Enums\AlertSeverity;
use App\Enums\BinAlertStatus;
use App\Enums\BinAlertType;
use App\Http\Controllers\API\Concerns\PaginatesResources;
use App\Http\Controllers\Controller;
use App\Http\Requests\BinAlert\AlertPreferencesRequest;
use App\Http\Requests\BinAlert\BinAlertIndexRequest;
use App\Http\Requests\BinAlert\ResolveBinAlertRequest;
use App\Http\Resources\BinAlertResource;
use App\Http\Responses\ApiResponse;
use App\Models\SmartBinAlert;
use App\Services\SmartBins\Alerts\BinAlertNotifier;
use App\Services\SmartBins\Alerts\BinAlertService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;

/** /admin/smart-bin-alerts (STEP 16), needs smart-bins.manage. */
class BinAlertController extends Controller
{
    use PaginatesResources;

    public function __construct(
        private readonly BinAlertService $alerts,
        private readonly BinAlertNotifier $notifier,
    ) {}

    /** Most severe first, then oldest first. */
    public function index(BinAlertIndexRequest $request): JsonResponse
    {
        $f = $request->validated();
        $query = SmartBinAlert::query()->with(['smartBin.activeTask', 'acknowledger', 'resolver'])
            ->when(! empty($f['type']), fn ($q) => $q->where('type', $f['type']))
            ->when(! empty($f['severity']), fn ($q) => $q->where('severity', $f['severity']))
            ->when(! empty($f['smart_bin_id']), fn ($q) => $q->where('smart_bin_id', $f['smart_bin_id']))
            ->when(trim((string) ($f['area'] ?? '')) !== '', function ($q) use ($f) {
                $like = '%'.addcslashes(trim($f['area']), '%_\\').'%';
                $q->whereHas('smartBin', fn ($b) => $b->withTrashed()->where(fn ($w) => $w->where('area', 'like', $like)->orWhere('upazila', 'like', $like)->orWhere('district', 'like', $like)));
            })
            ->when(trim((string) ($f['search'] ?? '')) !== '', function ($q) use ($f) {
                $like = '%'.addcslashes(trim($f['search']), '%_\\').'%';
                $q->where(fn ($w) => $w->where('title', 'like', $like)->orWhereHas('smartBin', fn ($b) => $b->withTrashed()->where('bin_code', 'like', $like)->orWhere('name', 'like', $like)));
            });
        match ($f['status'] ?? 'unresolved') {
            'unresolved' => $query->unresolved(),
            'all' => null,
            default => $query->where('status', $f['status']),
        };
        $resolved = ($f['status'] ?? 'unresolved') === 'resolved';
        $page = $query->orderByRaw("FIELD(severity, 'critical', 'warning', 'info')")
            ->when($resolved, fn ($q) => $q->orderByDesc('resolved_at'), fn ($q) => $q->orderBy('opened_at'))
            ->orderBy('id')->paginate((int) ($f['per_page'] ?? 25));

        return $this->paginated($page, $request, fn ($a) => (new BinAlertResource($a))->resolve($request), 'Bin alerts retrieved successfully');
    }

    /** Cards and the sidebar count. */
    public function summary(): JsonResponse
    {
        $rows = SmartBinAlert::query()->unresolved()->selectRaw('type, severity, status, COUNT(*) AS n, MIN(opened_at) AS oldest')->groupBy('type', 'severity', 'status')->get();
        $by = fn (string $col, string $value) => (int) $rows->where($col, $value)->sum('n');

        return ApiResponse::success([
            'unresolved' => (int) $rows->sum('n'),
            'open' => (int) $rows->filter(fn ($r) => $r->status === BinAlertStatus::Open)->sum('n'),
            'acknowledged' => (int) $rows->filter(fn ($r) => $r->status === BinAlertStatus::Acknowledged)->sum('n'),
            'by_severity' => collect(AlertSeverity::cases())->mapWithKeys(fn ($s) => [$s->value => (int) $rows->filter(fn ($r) => $r->severity === $s)->sum('n')]),
            'by_type' => collect(BinAlertType::cases())->mapWithKeys(fn ($t) => [$t->value => (int) $rows->filter(fn ($r) => $r->type === $t)->sum('n')]),
            'oldest_critical_at' => optional($rows->filter(fn ($r) => $r->severity === AlertSeverity::Critical)->min('oldest'), fn ($d) => Carbon::parse($d)->toIso8601String()),
            'resolved_today' => SmartBinAlert::query()->where('status', BinAlertStatus::Resolved->value)->where('resolved_at', '>=', now(config('ecocycle.collection.timezone'))->startOfDay()->setTimezone(config('app.timezone')))->count(),
        ], 'Bin alert summary retrieved successfully');
    }

    public function acknowledge(Request $request, SmartBinAlert $alert): JsonResponse
    {
        $alert = $this->alerts->acknowledge($alert, $request->user());

        return ApiResponse::success((new BinAlertResource($alert->load(['smartBin.activeTask', 'acknowledger', 'resolver'])))->resolve($request), 'Alert acknowledged');
    }

    public function acknowledgeMany(Request $request): JsonResponse
    {
        $v = $request->validate(['alert_ids' => ['required', 'array', 'min:1', 'max:200'], 'alert_ids.*' => ['integer', 'min:1']]);
        $n = $this->alerts->acknowledgeMany(array_map('intval', $v['alert_ids']), $request->user());

        return ApiResponse::success(['acknowledged' => $n], "{$n} ".($n === 1 ? 'alert' : 'alerts').' acknowledged');
    }

    public function resolve(ResolveBinAlertRequest $request, SmartBinAlert $alert): JsonResponse
    {
        $alert = $this->alerts->resolve($alert, $request->user(), $request->validated('resolution_note'));

        return ApiResponse::success((new BinAlertResource($alert->load(['smartBin.activeTask', 'acknowledger', 'resolver'])))->resolve($request), 'Alert resolved');
    }

    public function preferences(Request $request): JsonResponse
    {
        return ApiResponse::success($this->presentPreferences($this->notifier->preferences($request->user())), 'Alert preferences retrieved successfully');
    }

    public function savePreferences(AlertPreferencesRequest $request): JsonResponse
    {
        $saved = $this->notifier->savePreferences($request->user(), $request->validated('preferences'));

        return ApiResponse::success($this->presentPreferences($saved), 'Alert preferences saved');
    }

    /** @param array<string, array{in_app: bool, email: bool}> $p */
    private function presentPreferences(array $p): array
    {
        return collect(BinAlertType::cases())->map(fn ($t) => [
            'type' => $t->value, 'label' => $t->label(), 'severity' => $t->severity()->value,
            'in_app' => $p[$t->value]['in_app'], 'email' => $p[$t->value]['email'],
            'in_app_locked' => $t === BinAlertType::Overflow,
            'email_when' => $t === BinAlertType::Overflow ? 'at once' : ($t === BinAlertType::AlmostFull ? 'in the daily summary (off by default)' : 'in the 08:00 daily summary'),
        ])->values()->all();
    }
}
