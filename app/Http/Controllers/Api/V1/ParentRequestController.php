<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\IndexParentRequestsRequest;
use App\Http\Requests\Api\V1\ReviewParentRequestRequest;
use App\Http\Requests\Api\V1\StoreIdUploadRequest;
use App\Http\Resources\Api\V1\ParentRequestResource;
use App\Models\ParentRequest;
use App\Models\User;
use App\Services\Auth\UserCapabilitiesService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Http\Response;
use Illuminate\Validation\ValidationException;
use Spatie\Permission\Models\Role;

class ParentRequestController extends Controller
{
    public function index(IndexParentRequestsRequest $request): AnonymousResourceCollection
    {
        $actor = $request->user();
        abort_if(! $actor, Response::HTTP_UNAUTHORIZED);
        $this->ensureParentRequestReviewer($actor);

        $filters = $request->validated();

        $query = ParentRequest::query()
            ->with(['requesterUser', 'reviewedByUser'])
            ->orderByDesc('id');

        if (isset($filters['status'])) {
            $query->where('status', (string) $filters['status']);
        }

        if (isset($filters['requester_user_id'])) {
            $query->where('requester_user_id', (int) $filters['requester_user_id']);
        }

        $requests = $query
            ->paginate((int) ($filters['per_page'] ?? 20))
            ->appends($request->query());

        return ParentRequestResource::collection($requests);
    }

    public function store(StoreIdUploadRequest $request, UserCapabilitiesService $capabilitiesService): JsonResponse
    {
        $actor = $request->user();
        abort_if(! $actor, Response::HTTP_UNAUTHORIZED);

        if (! $capabilitiesService->isParentRequestRoleEligible($actor)) {
            abort(Response::HTTP_FORBIDDEN, 'This account cannot apply for parent access.');
        }

        if ($capabilitiesService->hasPendingParentRequest($actor)) {
            throw ValidationException::withMessages([
                'status' => ['You already have a pending parent application.'],
            ]);
        }

        $parentRequest = ParentRequest::query()->create([
            'requester_user_id' => $actor->id,
            'status' => 'for_verification',
        ]);

        $parentRequest->id_front_image = $request
            ->file('id_front_image')
            ?->store("id-uploads/parent-requests/{$parentRequest->id}", 'local');
        $parentRequest->id_back_image = $request
            ->file('id_back_image')
            ?->store("id-uploads/parent-requests/{$parentRequest->id}", 'local');
        $parentRequest->save();

        $parentRequest->load('requesterUser');

        return (new ParentRequestResource($parentRequest))
            ->response()
            ->setStatusCode(Response::HTTP_CREATED);
    }

    public function review(
        ReviewParentRequestRequest $request,
        ParentRequest $parentRequest
    ): ParentRequestResource {
        $actor = $request->user();
        abort_if(! $actor, Response::HTTP_UNAUTHORIZED);
        $this->ensureParentRequestReviewer($actor);

        if ($parentRequest->status !== 'for_verification') {
            throw ValidationException::withMessages([
                'status' => ['Only pending parent applications can be reviewed.'],
            ]);
        }

        $payload = $request->validated();
        $nextStatus = (string) $payload['status'];

        $parentRequest->status = $nextStatus;
        $parentRequest->reviewed_by_user_id = $actor->id;
        $parentRequest->reviewed_at = now();
        $parentRequest->save();

        if ($nextStatus === 'approved' && $parentRequest->requesterUser) {
            $playerRole = Role::findOrCreate('player', 'sanctum');
            $parentRole = Role::findOrCreate('parent', 'sanctum');

            $parentRequest->requesterUser->assignRole($playerRole);
            $parentRequest->requesterUser->assignRole($parentRole);
        }

        $parentRequest->load(['requesterUser', 'reviewedByUser']);

        return new ParentRequestResource($parentRequest);
    }

    public function cancel(Request $request, ParentRequest $parentRequest): ParentRequestResource
    {
        $actor = $request->user();
        abort_if(! $actor, Response::HTTP_UNAUTHORIZED);
        abort_if((int) $actor->id !== (int) $parentRequest->requester_user_id, Response::HTTP_FORBIDDEN);

        if ($parentRequest->status !== 'for_verification') {
            throw ValidationException::withMessages([
                'status' => ['Only pending parent applications can be cancelled.'],
            ]);
        }

        $parentRequest->status = 'cancelled';
        $parentRequest->reviewed_by_user_id = null;
        $parentRequest->reviewed_at = null;
        $parentRequest->save();
        $parentRequest->load('requesterUser');

        return new ParentRequestResource($parentRequest);
    }

    private function ensureParentRequestReviewer(User $user): void
    {
        abort_if(
            ! $user->hasAnyRole(['admin', 'moderator']),
            Response::HTTP_FORBIDDEN,
            'Only admins or moderators can review parent applications.'
        );
    }
}
