<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\UpdateAdminUserRestrictionRequest;
use App\Http\Resources\Api\V1\AdminUserRestrictionResource;
use App\Models\User;
use App\Services\Admin\AdminUserSuspensionService;

class AdminUserController extends Controller
{
    public function __construct(private readonly AdminUserSuspensionService $suspensionService) {}

    public function suspend(
        UpdateAdminUserRestrictionRequest $request,
        User $user
    ): AdminUserRestrictionResource {
        $validated = $request->validated();

        $updated = $this->suspensionService->suspend(
            $user,
            (string) $validated['duration'],
            $validated['reason'] ?? null
        );

        return (new AdminUserRestrictionResource($updated))
            ->additional(['message' => 'Account restricted.']);
    }

    public function unsuspend(User $user): AdminUserRestrictionResource
    {
        $updated = $this->suspensionService->unsuspend($user);

        return (new AdminUserRestrictionResource($updated))
            ->additional(['message' => 'Account restriction lifted.']);
    }
}
