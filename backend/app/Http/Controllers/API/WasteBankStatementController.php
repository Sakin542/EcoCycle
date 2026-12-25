<?php

namespace App\Http\Controllers\API;

use App\Enums\PermissionSlug;
use App\Http\Controllers\Controller;
use App\Http\Responses\ApiResponse;
use App\Jobs\WasteBank\GenerateStatementJob;
use App\Models\AuditLog;
use App\Models\WasteBankStatement;
use App\Services\WasteBank\StatementService;
use App\Services\WasteBankService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * /waste-bank/statements (STEP 19): the resident's monthly statements; request a missing past
 * month; download (owner, or an admin with waste-bank.manage). Files are private; links need login.
 */
class WasteBankStatementController extends Controller
{
    public function __construct(private readonly StatementService $statements, private readonly WasteBankService $banks) {}

    public function index(Request $request): JsonResponse
    {
        $bank = $this->banks->accountFor($request->user());
        $rows = WasteBankStatement::query()->where('waste_bank_id', $bank->id)->orderByDesc('month')->get();

        return ApiResponse::success([
            'statements' => $rows->map(fn ($s) => $this->row($s))->values(),
            'last_month' => $this->statements->lastMonth(),
            'opened' => $bank->created_at?->setTimezone(config('ecocycle.waste_bank.timezone'))->format('Y-m'),
        ], 'Statements retrieved successfully');
    }

    public function store(Request $request): JsonResponse
    {
        $month = $request->validate(['month' => ['required', 'string', 'regex:/^\d{4}-(0[1-9]|1[0-2])$/']])['month'];
        $bank = $this->banks->accountFor($request->user());
        $this->statements->assertCanRequest($bank, $month);
        $existing = WasteBankStatement::query()->where('waste_bank_id', $bank->id)->where('month', $month)->first();
        if ($existing?->status === 'ready') {
            return ApiResponse::success($this->row($existing), 'This statement is ready');
        }
        GenerateStatementJob::dispatch($bank->id, $month);

        return ApiResponse::success(['month' => $month, 'status' => 'queued'], 'Your statement is being made. You get a message when it is ready.', 202);
    }

    public function download(Request $request, WasteBankStatement $statement): StreamedResponse
    {
        $user = $request->user();
        $owner = (int) $statement->bank?->user_id === (int) $user->id && $user->hasPermission(PermissionSlug::WasteBankViewOwn);
        $admin = $user->hasPermission(PermissionSlug::WasteBankManage);
        abort_unless(($owner || $admin) && $statement->status === 'ready' && $statement->path, 404);
        if (! $owner) {
            AuditLog::record('waste_bank_statement_downloaded', $statement, null, ['month' => $statement->month], $user);
        }

        return Storage::disk(config('ecocycle.waste_bank.statements.disk'))->download($statement->path,
            "EcoCycle-statement-{$statement->bank?->account_code}-{$statement->month}.pdf", ['Content-Type' => 'application/pdf']);
    }

    /** @return array<string, mixed> */
    private function row(WasteBankStatement $s): array
    {
        return [
            'id' => $s->id, 'month' => $s->month, 'status' => $s->status,
            'opening_balance' => (string) $s->opening_balance, 'total_in' => (string) $s->total_in, 'total_out' => (string) $s->total_out,
            'closing_balance' => (string) $s->closing_balance, 'held_at_end' => (string) $s->held_at_end, 'entries' => $s->entries, 'points' => $s->points,
            'created_at' => $s->created_at?->toIso8601String(),
        ];
    }
}
