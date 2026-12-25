<?php

namespace App\Providers;

use App\Contracts\ImageSimilarity;
use App\Contracts\RouteDistanceCalculator;
use App\Contracts\TextModerator;
use App\Events\BinOverflowDetected;
use App\Events\BinProblemReported;
use App\Events\MaterialPriceActivated;
use App\Events\RecyclingSubmissionCompleted;
use App\Jobs\WasteBank\CreateDepositJob;
use App\Models\MaterialPrice;
use App\Services\ImageSimilarity\NullImageSimilarity;
use App\Services\LiveRecords;
use App\Services\Moderation\RuleTextModerator;
use App\Services\Recycling\SubmissionLifecycle;
use App\Services\Routing\RouteBroadcaster;
use App\Services\Routing\StraightLineDistanceCalculator;
use App\Services\SmartBins\Alerts\BinAlertQueue;
use App\Services\SmartBins\Estimation\BinFillEstimator;
use App\Services\SmartBins\Estimation\FillLevelEstimator;
use App\Services\SmartBins\SmartBinBroadcaster;
use App\Services\VehicleBroadcaster;
use App\Services\WasteBank\DepositService;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;
use Illuminate\Support\Str;
use Illuminate\Validation\Rules\Password;

class AppServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        // STEP 20: the "Automatic text check" (rules and word lists). A trained model can replace it later.
        $this->app->bind(TextModerator::class, RuleTextModerator::class);
        // One per request/job: collects vehicle changes and pushes them after commit (STEP 12).
        $this->app->scoped(VehicleBroadcaster::class);
        // The same for smart bins (STEP 14).
        $this->app->scoped(SmartBinBroadcaster::class);
        // And for collection routes (live map, collector page, resident tracking).
        $this->app->scoped(RouteBroadcaster::class);
        // And for pickups, waste reports, cleanups and collectors (live pages).
        $this->app->scoped(LiveRecords::class);
        // STEP 16: bins whose alerts need checking after the transaction commits.
        $this->app->scoped(BinAlertQueue::class);
        // Duplicate detection's photo comparison (STEP 09). Swap for a pHash / embedding implementation later.
        $this->app->bind(ImageSimilarity::class, NullImageSimilarity::class);
        // Route distances and times (STEP 13): a straight-line estimate. Swap for a road-network calculator later (STEP 39).
        $this->app->bind(RouteDistanceCalculator::class, StraightLineDistanceCalculator::class);
        // Bin fill estimates (STEP 15): the median fill rate. The machine-learning steps (34-38) can bind their own model.
        $this->app->bind(FillLevelEstimator::class, BinFillEstimator::class);
    }

    public function boot(): void
    {
        // Outside production, surface lazy loading and silently dropped attributes as errors.
        Model::shouldBeStrict(! $this->app->isProduction());

        Password::defaults(fn () => $this->app->isProduction()
            ? Password::min(8)->mixedCase()->numbers()->uncompromised()
            : Password::min(8)->mixedCase()->numbers());

        $this->configureRateLimiting();
        LiveRecords::register();
        // STEP 18: pickup submissions follow their collection request.
        SubmissionLifecycle::register();

        // STEP 16: quick alerts from the STEP 14 events (after the transaction is saved).
        Event::listen(BinOverflowDetected::class, fn (BinOverflowDetected $e) => app(BinAlertQueue::class)->touched($e->bin->id));
        Event::listen(BinProblemReported::class, fn (BinProblemReported $e) => app(BinAlertQueue::class)->touched($e->report->smart_bin_id));
        // STEP 19: a completed submission becomes a waste bank deposit (queued, once); a new price
        // recalculates deposits that waited for it.
        Event::listen(RecyclingSubmissionCompleted::class, fn (RecyclingSubmissionCompleted $e) => CreateDepositJob::dispatch($e->submissionId));
        Event::listen(MaterialPriceActivated::class, fn (MaterialPriceActivated $e) => app(DepositService::class)->retryPending(
            (int) MaterialPrice::query()->whereKey($e->materialPriceId)->value('waste_category_id') ?: null));
    }

    private function configureRateLimiting(): void
    {
        // General API traffic: per user when signed in, otherwise per IP.
        RateLimiter::for('api', fn (Request $request) => Limit::perMinute(config('ecocycle.rate_limits.api'))
            ->by($request->user()?->id ?: $request->ip()));

        // Login/register: per email+IP, so guessing one account's password is capped
        // without letting an attacker lock that account out from other IPs.
        RateLimiter::for('auth', fn (Request $request) => Limit::perMinute(config('ecocycle.rate_limits.auth'))
            ->by(Str::lower((string) $request->input('email')).'|'.$request->ip()));

        // Verification emails and link checks: per user when signed in, otherwise per IP.
        RateLimiter::for('verification', fn (Request $request) => Limit::perMinute(config('ecocycle.rate_limits.verification'))
            ->by('verify|'.($request->user()?->id ?: $request->ip())));

        // Address lookups from the map: per user (Nominatim itself is limited app-wide in ReverseGeocoder).
        RateLimiter::for('geocode', fn (Request $request) => Limit::perMinute(20)->by('geocode|'.($request->user()?->id ?: $request->ip())));

        // Waste reports: new reports and photo uploads per user (STEP 08). Reading is not limited beyond 'api'.
        RateLimiter::for('waste-reports', fn (Request $request) => [
            Limit::perMinute(10)->by('wr-min|'.($request->user()?->id ?: $request->ip())),
            Limit::perHour(40)->by('wr-hour|'.($request->user()?->id ?: $request->ip())),
        ]);

        // Cleanup before/after photo uploads, per user (STEP 09).
        RateLimiter::for('cleanup-evidence', fn (Request $request) => [
            Limit::perMinute(20)->by('ce-min|'.($request->user()?->id ?: $request->ip())),
            Limit::perHour(120)->by('ce-hour|'.($request->user()?->id ?: $request->ip())),
        ]);

        // Pickup bookings, recurring schedules and missed pickup reports, per user (STEP 10).
        RateLimiter::for('collection-requests', fn (Request $request) => [
            Limit::perMinute(10)->by('cr-min|'.($request->user()?->id ?: $request->ip())),
            Limit::perHour(60)->by('cr-hour|'.($request->user()?->id ?: $request->ip())),
        ]);

        // Vehicle photos, documents, receipts and fuel logs (STEP 12), per user.
        RateLimiter::for('vehicle-uploads', fn (Request $request) => [
            Limit::perMinute(20)->by('vu-min|'.($request->user()?->id ?: $request->ip())),
            Limit::perHour(200)->by('vu-hour|'.($request->user()?->id ?: $request->ip())),
        ]);

        // CSV exports and document download links (STEP 12), per user.
        // A statistics URL answers both the page's numbers (JSON) and its CSV download: only the download
        // counts against an export limit. The JSON is an ordinary page read, limited by 'api' like every
        // other read (the 5-10 a minute export limits refused the numbers after a few quick page loads).
        $download = fn (Request $request) => ! $request->routeIs('*statistics') || $request->query('format') === 'csv';

        RateLimiter::for('vehicle-exports', fn (Request $request) => $download($request)
            ? Limit::perMinute(10)->by('ve|'.($request->user()?->id ?: $request->ip()))
            : Limit::none());

        // Collection routes (STEP 13): the collector's phone sends at most one position per 20 s, and
        // route pages poll every 20–30 s. Both have their own per-user limits instead of `api`.
        RateLimiter::for('route-positions', fn (Request $request) => Limit::perMinute((int) config('ecocycle.routes.position_rate_per_minute'))->by('rp|'.($request->user()?->id ?: $request->ip())));
        RateLimiter::for('route-live', fn (Request $request) => Limit::perMinute((int) config('ecocycle.routes.live_rate_per_minute'))->by('rl|'.($request->user()?->id ?: $request->ip())));

        // Smart bins (STEP 14): fill levels / emptied, and registrations / problem photos, per user.
        RateLimiter::for('smart-bin-updates', fn (Request $request) => [
            Limit::perMinute((int) config('ecocycle.smart_bins.update_rate_per_minute'))->by('sbu-min|'.($request->user()?->id ?: $request->ip())),
            Limit::perHour(600)->by('sbu-hour|'.($request->user()?->id ?: $request->ip())),
        ]);
        // STEP 17: reviews (create, edit, delete) per person.
        RateLimiter::for('center-reviews', fn (Request $request) => [
            Limit::perMinute(5)->by('rcr-min|'.($request->user()?->id ?: $request->ip())),
            Limit::perDay(30)->by('rcr-day|'.($request->user()?->id ?: $request->ip())),
        ]);
        // STEP 18: recycling photos, code search at the counter and CSV exports.
        RateLimiter::for('recycling-photos', fn (Request $request) => [
            Limit::perMinute(20)->by('rcp-min|'.($request->user()?->id ?: $request->ip())),
            Limit::perDay(300)->by('rcp-day|'.($request->user()?->id ?: $request->ip())),
        ]);
        // STEP 19: waste bank. CSV / PDF downloads; payout requests; cash codes (the counter tries a code).
        RateLimiter::for('waste-bank-exports', fn (Request $request) => [
            Limit::perMinute(6)->by('wbx-min|'.($request->user()?->id ?: $request->ip())),
        ]);
        RateLimiter::for('waste-bank-redemptions', fn (Request $request) => [
            Limit::perMinute(5)->by('wbr-min|'.($request->user()?->id ?: $request->ip())),
            Limit::perDay(30)->by('wbr-day|'.($request->user()?->id ?: $request->ip())),
        ]);
        RateLimiter::for('waste-bank-cash-codes', fn (Request $request) => [
            Limit::perMinute(10)->by('wbc-min|'.($request->user()?->id ?: $request->ip())),
        ]);
        // STEP 20: marketplace posts, reports, chat (Part B).
        RateLimiter::for('marketplace-posts', fn (Request $request) => [
            Limit::perMinute(10)->by('mkp-min|'.($request->user()?->id ?: $request->ip())),
            Limit::perDay(60)->by('mkp-day|'.($request->user()?->id ?: $request->ip())),
        ]);
        RateLimiter::for('marketplace-reports', fn (Request $request) => [
            Limit::perMinute(10)->by('mkr-min|'.($request->user()?->id ?: $request->ip())),
        ]);
        RateLimiter::for('recycling-code-search', fn (Request $request) => [
            Limit::perMinute(30)->by('rcs-min|'.($request->user()?->id ?: $request->ip())),
        ]);
        RateLimiter::for('recycling-exports', fn (Request $request) => $download($request)
            ? [Limit::perMinute(5)->by('rce-min|'.($request->user()?->id ?: $request->ip()))]
            : Limit::none());
        RateLimiter::for('recycling-submissions', fn (Request $request) => [
            Limit::perMinute(20)->by('rsu-min|'.($request->user()?->id ?: $request->ip())),
        ]);
        // STEP 15: residents' bin reports (the daily limit is checked in BinReportService).
        RateLimiter::for('bin-reports', fn (Request $request) => [
            Limit::perMinute(5)->by('sbr-min|'.($request->user()?->id ?: $request->ip())),
        ]);
        RateLimiter::for('smart-bin-uploads', fn (Request $request) => [
            Limit::perMinute((int) config('ecocycle.smart_bins.upload_rate_per_minute'))->by('sbp-min|'.($request->user()?->id ?: $request->ip())),
            Limit::perHour(100)->by('sbp-hour|'.($request->user()?->id ?: $request->ip())),
        ]);

        // Forgot/reset password, per email+IP. The password broker also allows
        // only one reset email per address every 60 seconds (config/auth.php).
        RateLimiter::for('password-reset', fn (Request $request) => Limit::perMinute(config('ecocycle.rate_limits.password_reset'))
            ->by('reset|'.Str::lower((string) $request->input('email')).'|'.$request->ip()));
    }
}
