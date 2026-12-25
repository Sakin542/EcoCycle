<?php

namespace App\Http\Controllers\API;

use App\Http\Controllers\Controller;
use App\Http\Responses\ApiResponse;
use App\Models\Organization;
use App\Services\Marketplace\OrganizationProfiles;
use App\Services\Marketplace\OrganizationVerificationService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * /organizations/verification (STEP 20): apply as a recycler or NGO (you become the owner of a new
 * organization), see your organizations and their checks, change their details (a new name,
 * number or documents needs a new check). Only an owner or admin of the organization acts for it.
 */
class OrganizationVerificationController extends Controller
{
    public function __construct(private readonly OrganizationVerificationService $verifications, private readonly OrganizationProfiles $profiles) {}

    public function index(Request $request): JsonResponse
    {
        return ApiResponse::success($this->profiles->mine($request->user()), 'Your organizations retrieved successfully');
    }

    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'organization_id' => ['nullable', 'integer', 'min:1'],
            'name' => ['required_without:organization_id', 'nullable', 'string', 'min:3', 'max:150'],
            'type' => ['required', 'in:recycler,ngo'],
            'registration_number' => ['nullable', 'string', 'max:60'],
            'email' => ['nullable', 'email', 'max:255'],
            'phone' => ['nullable', 'string', 'max:30'],
            'description' => ['nullable', 'string', 'max:1000'],
            'license_number' => ['required', 'string', 'min:3', 'max:80'],
            'materials' => ['required_if:type,recycler', 'array'],
            'materials.*' => ['integer', 'min:1'],
            'service_area' => ['nullable', 'string', 'max:255'],
            'documents' => ['required', 'array', 'min:1', 'max:4'],
            'documents.*' => ['file', 'mimes:pdf,jpg,jpeg,png', 'max:10240'],
        ]);
        $v = $this->verifications->apply($request->user(), collect($data)->except('documents')->all(), $request->file('documents', []));

        return ApiResponse::success($this->profiles->verification($v), 'Application sent. An admin will check it.', 201);
    }

    public function update(Request $request, Organization $organization): JsonResponse
    {
        $data = $request->validate([
            'name' => ['sometimes', 'string', 'min:3', 'max:150'], 'registration_number' => ['sometimes', 'nullable', 'string', 'max:60'],
            'contact_person' => ['sometimes', 'nullable', 'string', 'max:120'], 'email' => ['sometimes', 'nullable', 'email', 'max:255'],
            'phone' => ['sometimes', 'nullable', 'string', 'max:30'], 'description' => ['sometimes', 'nullable', 'string', 'max:1000'],
            'license_number' => ['sometimes', 'string', 'max:80'],
            'documents' => ['sometimes', 'array', 'max:4'], 'documents.*' => ['file', 'mimes:pdf,jpg,jpeg,png', 'max:10240'],
        ]);
        $new = $this->verifications->updateOrganization($request->user(), $organization, collect($data)->except('documents')->all(), $request->file('documents', []));

        return ApiResponse::success($this->profiles->present($organization->refresh(), $request->user()),
            $new ? 'Saved. Because the name, number or documents changed, a new check is needed before the badge comes back.' : 'Saved');
    }
}
