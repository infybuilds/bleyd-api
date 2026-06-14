<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\IndexTournamentRequestsRequest;
use App\Http\Requests\Api\V1\ReviewTournamentRequestRequest;
use App\Http\Requests\Api\V1\StoreIdUploadRequest;
use App\Http\Resources\Api\V1\TournamentRequestResource;
use App\Models\OrganizerGrant;
use App\Models\TournamentRequest;
use App\Models\User;
use App\Services\Auth\UserCapabilitiesService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Http\Response;
use Illuminate\Validation\ValidationException;
use Spatie\Permission\Models\Role;

class TournamentRequestController extends Controller
{
    public function index(IndexTournamentRequestsRequest $request): AnonymousResourceCollection
    {
        $actor = $request->user();
        abort_if(! $actor, Response::HTTP_UNAUTHORIZED);
        $this->ensureAdminReviewer($actor);

        $filters = $request->validated();

        $query = TournamentRequest::query()
            ->with('requesterUser')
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

        return TournamentRequestResource::collection($requests);
    }

    public function store(StoreIdUploadRequest $request, UserCapabilitiesService $capabilitiesService): JsonResponse
    {
        $actor = $request->user();
        abort_if(! $actor, Response::HTTP_UNAUTHORIZED);

        if (! $capabilitiesService->isOrganizerRequestRoleEligible($actor)) {
            abort(Response::HTTP_FORBIDDEN, 'Only players can apply to become organizers.');
        }

        $hasPending = $capabilitiesService->hasPendingOrganizerRequest($actor);

        if ($hasPending) {
            throw ValidationException::withMessages([
                'status' => ['You already have a pending organizer application.'],
            ]);
        }

        $organizerRequest = TournamentRequest::query()->create([
            'requester_user_id' => $actor->id,
            'status' => 'for_verification',
            'expires_on' => null,
        ]);

        $organizerRequest->id_front_image = $request
            ->file('id_front_image')
            ?->store("id-uploads/organizer-requests/{$organizerRequest->id}", 'local');
        $organizerRequest->id_back_image = $request
            ->file('id_back_image')
            ?->store("id-uploads/organizer-requests/{$organizerRequest->id}", 'local');
        $organizerRequest->save();

        $organizerRequest->load('requesterUser');

        return (new TournamentRequestResource($organizerRequest))
            ->response()
            ->setStatusCode(Response::HTTP_CREATED);
    }

    public function review(
        ReviewTournamentRequestRequest $request,
        TournamentRequest $tournamentRequest
    ): TournamentRequestResource {
        $actor = $request->user();
        abort_if(! $actor, Response::HTTP_UNAUTHORIZED);
        $this->ensureAdminReviewer($actor);

        if ($tournamentRequest->status !== 'for_verification') {
            throw ValidationException::withMessages([
                'status' => ['Only pending organizer applications can be reviewed.'],
            ]);
        }

        $payload = $request->validated();
        $nextStatus = (string) $payload['status'];

        $tournamentRequest->status = $nextStatus;
        $tournamentRequest->expires_on = $payload['expires_on'] ?? null;
        $tournamentRequest->save();

        if ($nextStatus === 'approved') {
            $organizerRole = Role::findOrCreate('organizer', 'sanctum');
            $tournamentRequest->requesterUser?->assignRole($organizerRole);

            if ($tournamentRequest->requesterUser) {
                $grant = OrganizerGrant::query()->firstOrNew([
                    'user_id' => (int) $tournamentRequest->requesterUser->id,
                ]);

                if (! $grant->exists) {
                    $grant->free_tournament_creations_remaining = 5;
                }

                $grant->source_request_id = (int) $tournamentRequest->id;
                $grant->status = 'active';
                $grant->valid_until = $payload['expires_on'] ?? now()->addDays(365)->toDateString();
                $grant->last_renewed_at = now();
                $grant->save();
            }
        }

        $tournamentRequest->load('requesterUser');

        return new TournamentRequestResource($tournamentRequest);
    }

    public function cancel(Request $request, TournamentRequest $tournamentRequest): TournamentRequestResource
    {
        $actor = $request->user();
        abort_if(! $actor, Response::HTTP_UNAUTHORIZED);
        abort_if((int) $actor->id !== (int) $tournamentRequest->requester_user_id, Response::HTTP_FORBIDDEN);

        if ($tournamentRequest->status !== 'for_verification') {
            throw ValidationException::withMessages([
                'status' => ['Only pending organizer applications can be cancelled.'],
            ]);
        }

        $tournamentRequest->status = 'cancelled';
        $tournamentRequest->expires_on = null;
        $tournamentRequest->save();
        $tournamentRequest->load('requesterUser');

        return new TournamentRequestResource($tournamentRequest);
    }

    private function ensureAdminReviewer(User $user): void
    {
        abort_if(! $user->hasRole('admin'), Response::HTTP_FORBIDDEN, 'Only admins can review organizer applications.');
    }
}
