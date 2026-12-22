<?php

namespace App\Http\Controllers\API;

use App\Http\Controllers\Controller;
use App\Http\Requests\User\AssignRolesRequest;
use App\Http\Requests\User\IndexUsersRequest;
use App\Http\Requests\User\UpdateUserRequest;
use App\Http\Resources\UserResource;
use App\Http\Responses\ApiResponse;
use App\Models\User;
use App\Services\RoleService;
use App\Services\UserService;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Gate;

class UserController extends Controller
{
    public function __construct(
        private readonly UserService $users,
        private readonly RoleService $roles,
    ) {}

    public function index(IndexUsersRequest $request): JsonResponse
    {
        Gate::authorize('viewAny', User::class);

        return ApiResponse::paginated(
            $this->users->paginate($request->validated()),
            UserResource::class,
            'Users retrieved successfully',
        );
    }

    public function show(User $user): JsonResponse
    {
        Gate::authorize('view', $user);

        return ApiResponse::success(new UserResource($user->load('roles.permissions')), 'User retrieved successfully');
    }

    public function update(UpdateUserRequest $request, User $user): JsonResponse
    {
        Gate::authorize($request->has('status') ? 'updateStatus' : 'update', $user);

        $user = $this->users->update($user, $request->validated());

        return ApiResponse::success(new UserResource($user), 'User updated successfully');
    }

    public function assignRoles(AssignRolesRequest $request, User $user): JsonResponse
    {
        $roles = $this->roles->findBySlugs($request->validated('roles'));

        Gate::authorize('assignRoles', [$user, $roles]);

        return ApiResponse::success(new UserResource($this->roles->sync($user, $roles)), 'Roles updated successfully');
    }
}
