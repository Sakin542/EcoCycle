<?php

/*
 * STEP 19: real, separate PHP processes racing on the waste bank, started two at a time by
 * tests/Concurrency/run-waste-bank-concurrency.sh with a shared start signal (a file).
 * Runs ONLY against the scratch database "ecocycle_wb_concurrency"; it refuses any other.
 *
 *   php tests/Concurrency/waste_bank_worker.php setup                     -> ids (JSON)
 *   php tests/Concurrency/waste_bank_worker.php submission <resident_id>  -> a new completed submission id
 *   php tests/Concurrency/waste_bank_worker.php deposit <submission_id> <go_file>
 *   php tests/Concurrency/waste_bank_worker.php redeem <resident_id> <amount> <go_file>
 *   php tests/Concurrency/waste_bank_worker.php state <resident_id> <submission_id>
 *
 * Prints one JSON line.
 */

use App\Enums\RoleSlug;
use App\Models\MaterialPrice;
use App\Models\RecyclingCenter;
use App\Models\RecyclingSubmission;
use App\Models\RecyclingSubmissionItem;
use App\Models\Reward;
use App\Models\Role;
use App\Models\User;
use App\Models\WasteBank;
use App\Models\WasteBankDeposit;
use App\Models\WasteBankRedemption;
use App\Models\WasteBankTransaction;
use App\Models\WasteCategory;
use App\Services\WasteBank\DepositService;
use App\Services\WasteBank\MaterialPriceService;
use App\Services\WasteBank\RedemptionService;
use App\Services\WasteBankService;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;

require __DIR__.'/../../vendor/autoload.php';
$app = require __DIR__.'/../../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

if (config('database.connections.'.config('database.default').'.database') !== 'ecocycle_wb_concurrency') {
    fwrite(STDERR, "Refusing to run: this is not the scratch database ecocycle_wb_concurrency.\n");
    exit(2);
}
config(['ecocycle.waste_bank.deposits_from' => '2000-01-01']);
$mode = $argv[1] ?? '';
$out = fn (array $a) => print json_encode($a).PHP_EOL;
$wait = function (string $go) {
    DB::connection()->getPdo(); // connect before the signal
    echo json_encode(['ready' => getmypid()]), PHP_EOL;
    while (! file_exists($go)) {
        usleep(200);
    }
};

if ($mode === 'setup') {
    $admin = User::factory()->create(['email' => 'wb-admin-'.uniqid().'@example.test']);
    $admin->roles()->attach(Role::where('slug', RoleSlug::Admin->value)->value('id'));
    $resident = User::factory()->create(['email' => 'wb-res-'.uniqid().'@example.test', 'email_verified_at' => now()]);
    $resident->roles()->attach(Role::where('slug', RoleSlug::Resident->value)->value('id'));
    $center = RecyclingCenter::factory()->create(['verification_status' => 'verified']);
    $plastic = WasteCategory::query()->firstOrCreate(['slug' => 'plastic-wb'], ['name' => 'Plastic WB']);
    if (! MaterialPrice::query()->where('waste_category_id', $plastic->id)->exists()) {
        app(MaterialPriceService::class)->create($admin, ['waste_category_id' => $plastic->id, 'grade' => 'B', 'price_per_kg' => '7.75', 'starts_on' => '2020-01-01'], true);
    }
    app(WasteBankService::class)->deposit($resident, '3000.00', 'Opening balance (concurrency test)');
    $out(['resident' => $resident->id, 'center' => $center->id, 'plastic' => $plastic->id]);
    exit(0);
}

if ($mode === 'submission') {
    $resident = User::findOrFail((int) $argv[2]);
    $center = RecyclingCenter::query()->latest('id')->firstOrFail();
    $plastic = WasteCategory::where('slug', 'plastic-wb')->firstOrFail();
    $s = RecyclingSubmission::forceCreate(['submission_code' => 'RS-C'.strtoupper(substr(uniqid(), -8)), 'user_id' => $resident->id, 'recycling_center_id' => $center->id,
        'method' => 'drop_off', 'planned_date' => now()->toDateString(), 'status' => 'completed', 'received_at' => now(), 'completed_at' => now()]);
    RecyclingSubmissionItem::forceCreate(['recycling_submission_id' => $s->id, 'position' => 0, 'waste_category_id' => $plastic->id,
        'received_weight_kg' => '1.33', 'accepted_weight_kg' => '1.33', 'rejected_weight_kg' => '0.00', 'grade' => 'B']);
    $out(['submission' => $s->id]);
    exit(0);
}

if ($mode === 'deposit') {
    $wait($argv[3]);
    try {
        $d = app(DepositService::class)->createFor((int) $argv[2]);
        $out(['ok' => true, 'deposit' => $d?->id, 'status' => $d?->status?->value]);
    } catch (Throwable $e) {
        $out(['ok' => false, 'error' => get_class($e).': '.$e->getMessage()]);
    }
    exit(0);
}

if ($mode === 'redeem') {
    $resident = User::findOrFail((int) $argv[2]);
    $wait($argv[4]);
    try {
        $r = app(RedemptionService::class)->request($resident, ['amount' => $argv[3], 'method' => 'mobile_wallet', 'receiver' => ['provider' => 'bkash', 'number' => '01712345678'], 'password' => 'password']);
        $out(['ok' => true, 'redemption' => $r->id]);
    } catch (Throwable $e) {
        $out(['ok' => false, 'error' => class_basename($e).': '.$e->getMessage()]);
    }
    exit(0);
}

if ($mode === 'state') {
    $bank = WasteBank::where('user_id', (int) $argv[2])->firstOrFail();
    $sid = (int) ($argv[3] ?? 0);
    $deposit = WasteBankDeposit::where('recycling_submission_id', $sid)->get();
    $ledger = WasteBankTransaction::where('waste_bank_id', $bank->id)->get()->reduce(fn ($s, $t) => $t->direction->value === 'credit' ? bcadd($s, $t->amount, 2) : bcsub($s, $t->amount, 2), '0.00');
    $held = WasteBankRedemption::where('waste_bank_id', $bank->id)->whereIn('status', ['pending', 'approved'])->get()->reduce(fn ($s, $r) => bcadd($s, $r->amount, 2), '0.00');
    $out([
        'deposits' => $deposit->count(),
        'deposit_entries' => $deposit->first() ? WasteBankTransaction::where('reference_type', 'deposit')->where('reference_id', $deposit->first()->id)->count() : 0,
        'awards' => $deposit->first() ? Reward::where('waste_bank_deposit_id', $deposit->first()->id)->count() : 0,
        'balance' => (string) $bank->current_balance, 'ledger' => $ledger,
        'held' => (string) $bank->held_balance, 'open_requests_sum' => $held,
        'open_requests' => WasteBankRedemption::where('waste_bank_id', $bank->id)->whereIn('status', ['pending', 'approved'])->count(),
    ]);
    // reset open requests for the next round (cancel = release the hold once)
    WasteBankRedemption::where('waste_bank_id', $bank->id)->where('status', 'pending')->get()->each(fn ($r) => app(RedemptionService::class)->cancel($r, User::findOrFail((int) $argv[2])));
    exit(0);
}

fwrite(STDERR, "Unknown mode.\n");
exit(2);
