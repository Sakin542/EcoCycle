<?php

namespace App\Http\Controllers\API\Admin;

use App\Enums\OrgVerificationStatus;
use App\Http\Controllers\API\Concerns\PaginatesResources;
use App\Http\Controllers\Controller;
use App\Http\Requests\WasteBank\ReasonRequest;
use App\Http\Responses\ApiResponse;
use App\Models\OrganizationVerification;
use App\Models\WasteCategory;
use App\Services\Marketplace\OrganizationProfiles;
use App\Services\Marketplace\OrganizationVerificationService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/** /admin/marketplace/verifications (STEP 20), organizations.verify: check recycler and NGO applications. */
class OrganizationVerificationController extends Controller
{
    use PaginatesResources;

    public function __construct(private readonly OrganizationVerificationService $verifications, private readonly OrganizationProfiles $profiles) {}

    public function index(Request $request): JsonResponse
    {
        $f = $request->validate(['status' => ['nullable', Rule::enum(OrgVerificationStatus::class)], 'type' => ['nullable', 'in:recycler,ngo'], 'page' => ['nullable', 'integer', 'min:1']]);
        $page = OrganizationVerification::query()->with(['organization:id,name,organization_type,registration_number,status', 'applicant:id,name'])
            ->when($f['status'] ?? null, fn ($q, $s) => $q->where('status', $s))->when($f['type'] ?? null, fn ($q, $t) => $q->where('type', $t))
            ->orderByRaw("status = 'pending' DESC")->latest('id')->paginate(25);

        return $this->paginated($page, $request, fn ($v) => $this->row($v), 'Verifications retrieved successfully');
    }

    public function show(OrganizationVerification $verification): JsonResponse
    {
        $verification->load(['organization', 'applicant:id,name', 'reviewer:id,name']);

        return ApiResponse::success($this->row($verification) + [
            // Own key: row() already has 'documents' (a count), and + keeps the left value.
            'document_links' => $this->verifications->documentLinks($verification),
            'materials_names' => WasteCategory::query()->whereKey($verification->materials ?? [])->pluck('name'),
            'organization_detail' => ['registration_number' => $verification->organization?->registration_number, 'contact_person' => $verification->organization?->contact_person,
                'email' => $verification->organization?->email, 'phone' => $verification->organization?->phone, 'description' => $verification->organization?->description],
        ], 'Verification retrieved successfully');
    }

    public function approve(Request $request, OrganizationVerification $verification): JsonResponse
    {
        $f = $request->validate(['expires_on' => ['nullable', 'date_format:Y-m-d', 'after:today']]);

        return ApiResponse::success($this->row($this->verifications->approve($request->user(), $verification, $f['expires_on'] ?? null)->load(['organization', 'applicant'])), 'Verified');
    }

    public function reject(ReasonRequest $request, OrganizationVerification $verification): JsonResponse
    {
        return ApiResponse::success($this->row($this->verifications->reject($request->user(), $verification, $request->validated('reason'))->load(['organization', 'applicant'])), 'Rejected');
    }

    public function revoke(ReasonRequest $request, OrganizationVerification $verification): JsonResponse
    {
        return ApiResponse::success($this->row($this->verifications->revoke($request->user(), $verification, $request->validated('reason'))->load(['organization', 'applicant'])), 'Withdrawn');
    }

    /** @return array<string, mixed> */
    private function row(OrganizationVerification $v): array
    {
        return $this->profiles->verification($v) + [
            'organization' => $v->organization ? ['id' => $v->organization->id, 'name' => $v->organization->name, 'type' => $v->organization->organization_type?->value] : null,
            'applicant' => $v->applicant ? ['id' => $v->applicant->id, 'name' => $v->applicant->name] : null,
        ];
    }
}
