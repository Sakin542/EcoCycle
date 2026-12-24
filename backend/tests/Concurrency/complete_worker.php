<?php

/*
 * Part 1C: one real PHP process that completes a recycling submission, started by
 * tests/Concurrency/run-concurrent-completion.mjs (two copies at once, a shared start signal).
 * Runs only against the separate e2e database "ecocycle_e2e"; it refuses any other database.
 *
 *   php tests/Concurrency/complete_worker.php complete <submission_id> <user_id> <go_file> <base64 json rows>
 *   php tests/Concurrency/complete_worker.php usage <center_id>
 *
 * Prints one JSON line.
 */

use App\Events\RecyclingSubmissionCompleted;
use App\Models\RecyclingCenter;
use App\Models\RecyclingSubmission;
use App\Models\User;
use App\Services\Recycling\SubmissionReceivingService;
use App\Services\RecyclingCenters\CenterCapacityService;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;

require __DIR__.'/../../vendor/autoload.php';
$app = require __DIR__.'/../../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

if (config('database.connections.'.config('database.default').'.database') !== 'ecocycle_e2e') {
    fwrite(STDERR, "Refusing to run: this is not the e2e database.\n");
    exit(2);
}

$mode = $argv[1] ?? '';

if ($mode === 'usage') {
    $center = RecyclingCenter::withTrashed()->findOrFail((int) $argv[2]);
    echo json_encode(app(CenterCapacityService::class)->usage($center)), PHP_EOL;
    exit(0);
}

if ($mode !== 'complete') {
    fwrite(STDERR, "Unknown mode.\n");
    exit(2);
}

[$id, $userId, $go, $rows] = [(int) $argv[2], (int) $argv[3], $argv[4], json_decode(base64_decode($argv[5]), true)];
$submission = RecyclingSubmission::query()->findOrFail($id);
$user = User::query()->findOrFail($userId);
$service = app(SubmissionReceivingService::class);
$events = 0;
Event::listen(RecyclingSubmissionCompleted::class, function () use (&$events) {
    $events++;
});
DB::connection()->getPdo(); // connect before the signal, not after

echo json_encode(['ready' => getmypid()]), PHP_EOL;
while (! file_exists($go)) {
    usleep(200);
}

$out = ['pid' => getmypid(), 'submission' => $id, 'started' => microtime(true)];
try {
    $s = $service->complete($submission, $user, $rows, true);
    $out += ['outcome' => 'ok', 'status' => $s->status->value];
} catch (Throwable $e) {
    $out += ['outcome' => 'error', 'error' => get_class($e).': '.$e->getMessage()];
}
$out += ['finished' => microtime(true), 'events' => $events];
echo json_encode($out), PHP_EOL;
