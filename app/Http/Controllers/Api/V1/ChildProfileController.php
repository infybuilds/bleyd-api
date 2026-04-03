<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\StoreChildProfileRequest;
use App\Http\Requests\Api\V1\UpdateChildProfileRequest;
use App\Http\Resources\Api\V1\ChildProfileResource;
use App\Models\ChildProfile;
use App\Services\Parent\ChildProfileService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

class ChildProfileController extends Controller
{
    public function __construct(
        private readonly ChildProfileService $childProfileService
    ) {}

    public function index(Request $request): JsonResponse
    {
        $actor = $request->user();
        abort_if(! $actor, Response::HTTP_UNAUTHORIZED);

        $profiles = $this->childProfileService->listForParent($actor);

        return response()->json([
            'data' => ChildProfileResource::collection($profiles)->resolve(),
            'meta' => $this->childProfileService->buildMeta($actor, $profiles->count()),
        ]);
    }

    public function store(StoreChildProfileRequest $request): JsonResponse
    {
        $actor = $request->user();
        abort_if(! $actor, Response::HTTP_UNAUTHORIZED);

        $childProfile = $this->childProfileService->createForParent(
            $actor,
            array_merge($request->validated(), $request->resolvedLocation() ?? [])
        );

        return response()->json([
            'message' => 'Child profile created.',
            'data' => (new ChildProfileResource($childProfile))->resolve(),
        ], Response::HTTP_CREATED);
    }

    public function show(Request $request, ChildProfile $childProfile): JsonResponse
    {
        $actor = $request->user();
        abort_if(! $actor, Response::HTTP_UNAUTHORIZED);

        $childProfile = $this->childProfileService->getForParent($actor, $childProfile);

        return response()->json([
            'data' => (new ChildProfileResource($childProfile))->resolve(),
        ]);
    }

    public function update(UpdateChildProfileRequest $request, ChildProfile $childProfile): JsonResponse
    {
        $actor = $request->user();
        abort_if(! $actor, Response::HTTP_UNAUTHORIZED);

        $childProfile = $this->childProfileService->updateForParent(
            $actor,
            $childProfile,
            array_merge($request->validated(), $request->resolvedLocation() ?? [])
        );

        return response()->json([
            'message' => 'Child profile updated.',
            'data' => (new ChildProfileResource($childProfile))->resolve(),
        ]);
    }

    public function destroy(Request $request, ChildProfile $childProfile): JsonResponse
    {
        $actor = $request->user();
        abort_if(! $actor, Response::HTTP_UNAUTHORIZED);

        $this->childProfileService->deleteForParent($actor, $childProfile);

        return response()->json([
            'message' => 'Child profile removed.',
        ]);
    }
}
