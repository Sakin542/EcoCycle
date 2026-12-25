<?php

namespace App\Http\Controllers\API\Admin;

use App\Enums\ModerationActionType;
use App\Http\Controllers\Controller;
use App\Http\Responses\ApiResponse;
use App\Models\ContentFlag;
use App\Models\ModerationAppeal;
use App\Models\ModerationWord;
use App\Models\TextCheckResult;
use App\Services\Moderation\ModerationService;
use App\Services\Moderation\TextCheckService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * /admin/moderation (STEP 20), marketplace.moderate: the queue of reported and automatically
 * flagged things, one item with all flags, the owner's history and actions, decisions, appeals,
 * the word lists of the "Automatic text check" (add, switch off, test) and how each rule did.
 */
class ModerationController extends Controller
{
    public function __construct(private readonly ModerationService $moderation) {}

    public function queue(Request $request): JsonResponse
    {
        $f = $request->validate(['type' => ['nullable', 'string', 'max:20'], 'source' => ['nullable', 'in:user,text_rules,photo_check,model']]);

        return ApiResponse::success($this->moderation->queue($f['type'] ?? null, $f['source'] ?? null), 'Moderation queue retrieved successfully');
    }

    public function item(string $type, int $id): JsonResponse
    {
        return ApiResponse::success($this->moderation->detail($type, $id), 'Item retrieved successfully');
    }

    public function decide(Request $request, string $type, int $id): JsonResponse
    {
        $f = $request->validate([
            'action' => ['required', Rule::enum(ModerationActionType::class)], 'reason' => ['required', 'string', 'min:3', 'max:255'],
            'suspend_days' => ['nullable', 'integer', 'min:1', 'max:365'],
        ]);
        $a = $this->moderation->decide($request->user(), $type, $id, ModerationActionType::from($f['action']), $f['reason'], $f['suspend_days'] ?? null);

        return ApiResponse::success($this->moderation->presentAction($a->load(['staff', 'appeal'])), 'Decision saved');
    }

    public function reviewFlag(Request $request, ContentFlag $flag): JsonResponse
    {
        $f = $request->validate(['confirm' => ['required', 'boolean'], 'note' => ['nullable', 'string', 'max:255']]);
        $flag = $this->moderation->reviewFlag($request->user(), $flag, (bool) $f['confirm'], $f['note'] ?? null);

        return ApiResponse::success(['id' => $flag->id, 'status' => $flag->status], 'Flag reviewed');
    }

    public function appeals(Request $request): JsonResponse
    {
        $f = $request->validate(['open' => ['nullable', 'boolean']]);
        $rows = ModerationAppeal::query()->with(['action.staff:id,name', 'user:id,name'])
            ->when($f['open'] ?? true, fn ($q) => $q->whereNull('result'))->latest('id')->limit(100)->get();

        return ApiResponse::success($rows->map(fn (ModerationAppeal $ap) => [
            'id' => $ap->id, 'text' => $ap->text, 'result' => $ap->result, 'note' => $ap->decision_note, 'same_staff' => $ap->decided_by_same_staff,
            'user' => ['id' => $ap->user?->id, 'name' => $ap->user?->name], 'created_at' => $ap->created_at?->toIso8601String(),
            'action' => $ap->action ? $this->moderation->presentAction($ap->action) : null,
            'decided_by_you_before' => (int) $ap->action?->by === (int) $request->user()->id,
        ])->values(), 'Appeals retrieved successfully');
    }

    public function decideAppeal(Request $request, ModerationAppeal $appeal): JsonResponse
    {
        $f = $request->validate(['overturn' => ['required', 'boolean'], 'note' => ['required', 'string', 'min:3', 'max:255']]);
        $ap = $this->moderation->decideAppeal($request->user(), $appeal, (bool) $f['overturn'], $f['note']);

        return ApiResponse::success(['id' => $ap->id, 'result' => $ap->result, 'same_staff' => $ap->decided_by_same_staff], 'Appeal decided');
    }

    public function words(Request $request): JsonResponse
    {
        $f = $request->validate(['category' => ['nullable', 'in:payment,code,contact,price,forbidden,offensive']]);

        return ApiResponse::success(ModerationWord::query()->when($f['category'] ?? null, fn ($q, $c) => $q->where('category', $c))
            ->orderBy('category')->orderBy('term')->get(['id', 'term', 'language', 'category', 'points', 'active', 'needs_review']), 'Word list retrieved successfully');
    }

    public function storeWord(Request $request): JsonResponse
    {
        $f = $request->validate([
            'term' => ['required', 'string', 'min:2', 'max:80'], 'language' => ['required', 'in:en,bn,banglish'],
            'category' => ['required', 'in:payment,code,contact,price,forbidden,offensive'], 'points' => ['nullable', 'integer', 'min:1', 'max:5'],
        ]);
        $w = ModerationWord::query()->firstOrNew(['term' => mb_strtolower(trim($f['term'])), 'category' => $f['category']]);
        $w->fill(['language' => $f['language'], 'points' => $f['points'] ?? 2, 'active' => true]);
        $w->forceFill(['created_by' => $w->created_by ?? $request->user()->id, 'needs_review' => false])->save();

        return ApiResponse::success($w->only(['id', 'term', 'language', 'category', 'points', 'active', 'needs_review']), 'Word saved', 201);
    }

    public function updateWord(Request $request, ModerationWord $word): JsonResponse
    {
        $f = $request->validate(['active' => ['sometimes', 'boolean'], 'points' => ['sometimes', 'integer', 'min:1', 'max:5'], 'checked' => ['sometimes', 'boolean']]);
        $word->fill(array_intersect_key($f, array_flip(['active', 'points'])));
        if (! empty($f['checked'])) {
            $word->forceFill(['needs_review' => false]);
        }
        $word->save();

        return ApiResponse::success($word->only(['id', 'term', 'language', 'category', 'points', 'active', 'needs_review']), 'Word saved');
    }

    /** Try a text against the automatic text check without saving anything. */
    public function testText(Request $request, TextCheckService $text): JsonResponse
    {
        $f = $request->validate(['text' => ['required', 'string', 'max:2000'], 'kind' => ['nullable', 'in:listing,reuse,offer,message,review,request'], 'free' => ['nullable', 'boolean']]);
        $c = $text->check($f['text'], ['kind' => $f['kind'] ?? 'listing', 'free' => (bool) ($f['free'] ?? false)]);

        return ApiResponse::success(['decision' => $c->decision, 'points' => $c->points, 'rules' => $c->rules, 'checker' => $c->checker, 'user_message' => $c->userMessage(), 'error' => $c->error],
            'Automatic text check result (nothing was saved)');
    }

    /** Per rule: how many flags it made and how many staff confirmed or dismissed, plus blocked texts. */
    public function rules(): JsonResponse
    {
        $flags = ContentFlag::query()->where('source', 'text_rules')->selectRaw('rule, status, COUNT(*) AS n')->groupBy('rule', 'status')->get();
        $out = [];
        foreach ($flags as $r) {
            $out[$r->rule] ??= ['rule' => $r->rule, 'flags' => 0, 'open' => 0, 'confirmed' => 0, 'dismissed' => 0, 'blocked' => 0];
            $out[$r->rule]['flags'] += (int) $r->n;
            $out[$r->rule][$r->status] = (int) $r->n;
        }
        TextCheckResult::query()->where('decision', 'block')->where('created_at', '>=', now()->subDays(90))->get(['rules'])
            ->each(function ($r) use (&$out) {
                foreach (collect($r->rules)->where('block', true)->pluck('rule')->unique() as $rule) {
                    $out[$rule] ??= ['rule' => $rule, 'flags' => 0, 'open' => 0, 'confirmed' => 0, 'dismissed' => 0, 'blocked' => 0];
                    $out[$rule]['blocked']++;
                }
            });
        foreach ($out as &$row) {
            $decided = $row['confirmed'] + $row['dismissed'];
            $row['confirmed_percent'] = $decided ? (int) round($row['confirmed'] * 100 / $decided) : null;
        }

        return ApiResponse::success(['checker' => 'Automatic text check (rules and word lists)', 'rules' => array_values($out),
            'checks' => TextCheckResult::query()->selectRaw('decision, COUNT(*) AS n')->groupBy('decision')->pluck('n', 'decision'),
            'failures' => TextCheckResult::query()->whereNotNull('error')->count()], 'Rule results retrieved successfully');
    }
}
