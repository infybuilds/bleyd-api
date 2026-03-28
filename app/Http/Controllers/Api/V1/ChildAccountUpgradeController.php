<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\CompleteChildAccountUpgradeRequest;
use App\Http\Requests\Api\V1\StoreChildAccountUpgradeRequest;
use App\Http\Resources\Api\V1\ChildAccountUpgradeResource;
use App\Models\ChildProfile;
use App\Services\Auth\ChildAccountUpgradeService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

class ChildAccountUpgradeController extends Controller
{
    public function __construct(
        private readonly ChildAccountUpgradeService $childAccountUpgradeService
    ) {}

    public function store(StoreChildAccountUpgradeRequest $request, ChildProfile $childProfile): JsonResponse
    {
        $actor = $request->user();
        abort_if(! $actor, Response::HTTP_UNAUTHORIZED);

        $upgrade = $this->childAccountUpgradeService->initiateForParent(
            $actor,
            $childProfile,
            (string) $request->validated('email'),
        );

        return response()->json([
            'message' => 'Upgrade claim link sent.',
            'data' => (new ChildAccountUpgradeResource($upgrade))->resolve(),
        ], Response::HTTP_CREATED);
    }

    public function show(Request $request, string $token): JsonResponse
    {
        $upgrade = $this->childAccountUpgradeService->resolveClaim($token);

        return response()->json([
            'data' => (new ChildAccountUpgradeResource($upgrade))->resolve(),
        ]);
    }

    public function complete(CompleteChildAccountUpgradeRequest $request, string $token): JsonResponse
    {
        $upgrade = $this->childAccountUpgradeService->completeClaim(
            $token,
            (string) $request->validated('password'),
        );

        return response()->json([
            'message' => 'Account upgrade completed. You can now sign in.',
            'data' => (new ChildAccountUpgradeResource($upgrade))->resolve(),
        ]);
    }
}
