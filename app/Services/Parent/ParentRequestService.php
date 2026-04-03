<?php

namespace App\Services\Parent;

use App\Models\ParentRequest;
use App\Models\User;
use App\Services\Auth\UserCapabilitiesService;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Http\Response;
use Illuminate\Http\UploadedFile;
use Illuminate\Validation\ValidationException;
use Spatie\Permission\Models\Role;

class ParentRequestService
{
    public function __construct(
        private readonly UserCapabilitiesService $userCapabilitiesService
    ) {}

    /**
     * @param  array<string, mixed>  $filters
     */
    public function paginateForReviewer(User $actor, array $filters): LengthAwarePaginator
    {
        $this->ensureParentRequestReviewer($actor);

        $query = ParentRequest::query()
            ->with(['requesterUser', 'reviewedByUser'])
            ->orderByDesc('id');

        if (isset($filters['status'])) {
            $query->where('status', (string) $filters['status']);
        }

        if (isset($filters['request_type'])) {
            $query->where('request_type', (string) $filters['request_type']);
        }

        if (isset($filters['requester_user_id'])) {
            $query->where('requester_user_id', (int) $filters['requester_user_id']);
        }

        return $query->paginate((int) ($filters['per_page'] ?? 20));
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    public function createForUser(
        User $actor,
        array $payload,
        ?UploadedFile $frontImage,
        ?UploadedFile $backImage,
    ): ParentRequest {
        $requestType = (string) ($payload['request_type'] ?? ParentRequest::TYPE_PARENT_ACCESS);

        $this->validateRequestEligibility($actor, $requestType);

        $parentRequest = ParentRequest::query()->create([
            'requester_user_id' => $actor->id,
            'request_type' => $requestType,
            'requested_additional_slots' => $requestType === ParentRequest::TYPE_ADDITIONAL_CHILD_SLOT ? 1 : null,
            'status' => ParentRequest::STATUS_FOR_VERIFICATION,
        ]);

        $parentRequest->id_front_image = $frontImage
            ?->store("id-uploads/parent-requests/{$parentRequest->id}", 'local');
        $parentRequest->id_back_image = $backImage
            ?->store("id-uploads/parent-requests/{$parentRequest->id}", 'local');
        $parentRequest->save();

        return $parentRequest->fresh(['requesterUser', 'reviewedByUser']);
    }

    public function review(User $actor, ParentRequest $parentRequest, string $nextStatus): ParentRequest
    {
        $this->ensureParentRequestReviewer($actor);

        if ($parentRequest->status !== ParentRequest::STATUS_FOR_VERIFICATION) {
            throw ValidationException::withMessages([
                'status' => ['Only pending parent-related requests can be reviewed.'],
            ]);
        }

        $parentRequest->status = $nextStatus;
        $parentRequest->reviewed_by_user_id = $actor->id;
        $parentRequest->reviewed_at = now();
        $parentRequest->save();

        if (
            $nextStatus === ParentRequest::STATUS_APPROVED
            && $parentRequest->isParentAccess()
            && $parentRequest->requesterUser
        ) {
            $playerRole = Role::findOrCreate('player', 'sanctum');
            $parentRole = Role::findOrCreate('parent', 'sanctum');

            $parentRequest->requesterUser->assignRole($playerRole);
            $parentRequest->requesterUser->assignRole($parentRole);
        }

        return $parentRequest->fresh(['requesterUser', 'reviewedByUser']);
    }

    public function cancel(User $actor, ParentRequest $parentRequest): ParentRequest
    {
        abort_if((int) $actor->id !== (int) $parentRequest->requester_user_id, Response::HTTP_FORBIDDEN);

        if ($parentRequest->status !== ParentRequest::STATUS_FOR_VERIFICATION) {
            throw ValidationException::withMessages([
                'status' => ['Only pending parent-related requests can be cancelled.'],
            ]);
        }

        $parentRequest->status = ParentRequest::STATUS_CANCELLED;
        $parentRequest->reviewed_by_user_id = null;
        $parentRequest->reviewed_at = null;
        $parentRequest->save();

        return $parentRequest->fresh(['requesterUser', 'reviewedByUser']);
    }

    private function validateRequestEligibility(User $actor, string $requestType): void
    {
        if ($requestType === ParentRequest::TYPE_PARENT_ACCESS) {
            if (! $this->userCapabilitiesService->isParentRequestRoleEligible($actor)) {
                abort(Response::HTTP_FORBIDDEN, 'This account cannot apply for parent access.');
            }

            if ($this->userCapabilitiesService->hasPendingParentRequest($actor)) {
                throw ValidationException::withMessages([
                    'status' => ['You already have a pending parent application.'],
                ]);
            }

            return;
        }

        if ($requestType !== ParentRequest::TYPE_ADDITIONAL_CHILD_SLOT) {
            throw ValidationException::withMessages([
                'request_type' => ['Unsupported parent request type.'],
            ]);
        }

        if (! $actor->hasRole('parent')) {
            abort(Response::HTTP_FORBIDDEN, 'Only parent accounts can request additional child profile slots.');
        }

        if (! $this->userCapabilitiesService->canUseChildProfileFeatures()) {
            abort(503, 'Child profiles are temporarily unavailable until the latest migration is applied.');
        }

        if ($this->userCapabilitiesService->hasPendingAdditionalChildSlotRequest($actor)) {
            throw ValidationException::withMessages([
                'status' => ['You already have a pending additional child slot request.'],
            ]);
        }

        $managedChildrenCount = $this->userCapabilitiesService->countManagedChildrenFor($actor) ?? 0;
        $slotLimit = $this->userCapabilitiesService->childProfileSlotLimitFor($actor);

        if ($managedChildrenCount < $slotLimit) {
            throw ValidationException::withMessages([
                'children' => ['Use all current child profile slots before requesting another slot.'],
            ]);
        }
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
