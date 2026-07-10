<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\MigrateChildProfileRequest;
use App\Http\Resources\Api\V1\ChildAccountUpgradeResource;
use App\Models\ChildProfile;
use App\Services\Auth\ChildAccountUpgradeService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Response;

/**
 * Admin management of individual child profiles (PRD-09): hard removal, and admin-initiated
 * migration into a standalone player account via the existing claim-link upgrade flow.
 */
class AdminChildController extends Controller
{
    public function __construct(
        private readonly ChildAccountUpgradeService $childAccountUpgradeService
    ) {}

    /**
     * Hard-delete a child profile. The frontend gates this behind an explicit confirmation.
     */
    public function destroy(ChildProfile $childProfile): Response
    {
        $childProfile->delete();

        return response()->noContent();
    }

    /**
     * Admin-initiated migration: generate an account-upgrade claim link for the child's new
     * standalone player account. The recipient opens the link and sets a password; the resulting
     * account then manages its own email/password from profile settings.
     */
    public function migrate(MigrateChildProfileRequest $request, ChildProfile $childProfile): JsonResponse
    {
        $upgrade = $this->childAccountUpgradeService->initiateForAdmin(
            $childProfile,
            (string) $request->validated('email'),
        );

        return response()->json([
            'message' => 'Upgrade claim link sent.',
            'data' => (new ChildAccountUpgradeResource($upgrade))->resolve(),
        ], Response::HTTP_CREATED);
    }
}
