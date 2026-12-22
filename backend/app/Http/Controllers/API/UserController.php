<?php

namespace App\Http\Controllers\API;

use App\Http\Controllers\Controller;
use App\Http\Requests\User\AssignRolesRequest;
use App\Http\Requests\User\IndexUsersRequest;
use App\Http\Requests\User\UpdateUserRequest;
use App\Http\Resources\UserResource;
use App\Http\Responses\ApiResponse;
use App\Models\User;
use App\Services\UserService;
use Illuminate\Http\JsonResponse;

class UserController extends Controller
{
    public function __construct(private readonly UserService $users) {}

    public function index(IndexUsersRequest $request): JsonResponse
    {
        return ApiResponse::paginated(
            $this->users->paginate($request->validated()),
            UserResource::class,
            'Users retrieved successfully',
        );
    }

    public function show(User $user): JsonResponse
    {
        return ApiResponse::success(new UserResource($user->load('roles.permissions')), 'User retrieved successfully');
    }

    public function update(UpdateUserRequest $request, User $user): JsonResponse
    {
        $user = $this->users->update($request->user(), $user, $request->validated());

        return ApiResponse::success(new UserResource($user), 'User updated successfully');
    }

    public function assignRoles(AssignRolesRequest $request, User $user): JsonResponse
    {
        $user = $this->users->assignRoles($request->user(), $user, $request->validated('roles'));

        return ApiResponse::success(new UserResource($user), 'Roles updated successfully');
    }
}
