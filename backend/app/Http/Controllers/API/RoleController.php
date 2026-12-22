<?php

namespace App\Http\Controllers\API;

use App\Http\Controllers\Controller;
use App\Http\Resources\RoleResource;
use App\Http\Responses\ApiResponse;
use App\Services\RoleService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class RoleController extends Controller
{
    public function __construct(private readonly RoleService $roles) {}

    /** Every role with its permissions, for admin role-assignment screens. */
    public function index(Request $request): JsonResponse
    {
        return ApiResponse::success(
            RoleResource::collection($this->roles->all())->resolve($request),
            'Roles retrieved successfully',
        );
    }
}
