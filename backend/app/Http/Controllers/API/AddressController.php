<?php

namespace App\Http\Controllers\API;

use App\Http\Controllers\Controller;
use App\Http\Requests\StoreAddressRequest;
use App\Http\Requests\UpdateAddressRequest;
use App\Http\Resources\AddressResource;
use App\Http\Responses\ApiResponse;
use App\Models\Address;
use App\Services\AddressService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

/** The signed-in user's saved addresses. Ownership is enforced by AddressPolicy. */
class AddressController extends Controller
{
    public function __construct(private readonly AddressService $addresses) {}

    public function index(Request $request): JsonResponse
    {
        $list = $this->addresses->list($request->user());

        return ApiResponse::success(
            AddressResource::collection($list)->resolve($request),
            'Addresses retrieved successfully',
            200,
            ['count' => $list->count(), 'max' => AddressService::MAX_ADDRESSES],
        );
    }

    public function store(StoreAddressRequest $request): JsonResponse
    {
        $address = $this->addresses->create($request->user(), $request->validated());

        return ApiResponse::success(new AddressResource($address), 'Address saved', 201);
    }

    public function show(Address $address): JsonResponse
    {
        Gate::authorize('view', $address);

        return ApiResponse::success(new AddressResource($address), 'Address retrieved successfully');
    }

    public function update(UpdateAddressRequest $request, Address $address): JsonResponse
    {
        Gate::authorize('update', $address);

        return ApiResponse::success(new AddressResource($this->addresses->update($address, $request->validated())), 'Address updated');
    }

    public function destroy(Address $address): JsonResponse
    {
        Gate::authorize('delete', $address);

        $newDefault = $this->addresses->delete($address);

        return ApiResponse::success(
            ['new_default_address_id' => $newDefault?->id],
            $newDefault ? 'Address deleted. Your default address is now '.$newDefault->display_label.'.' : 'Address deleted',
        );
    }

    public function setDefault(Address $address): JsonResponse
    {
        Gate::authorize('setDefault', $address);

        return ApiResponse::success(new AddressResource($this->addresses->setDefault($address)), 'Default address updated');
    }
}
