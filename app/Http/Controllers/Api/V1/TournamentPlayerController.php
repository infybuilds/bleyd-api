<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\StoreTournamentPlayerRequest;
use App\Http\Requests\Api\V1\UpdateTournamentPlayerRequest;
use App\Http\Resources\Api\V1\TournamentPlayerResource;
use App\Models\PlayerProfile;
use App\Models\Tournament;
use App\Models\TournamentPlayer;
use App\Models\TournamentRegistration;
use App\Models\User;
use App\Services\Auth\ActivePlayerProfileResolver;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Http\Response;
use Illuminate\Validation\ValidationException;

class TournamentPlayerController extends Controller
{
    public function __construct(
        private readonly ActivePlayerProfileResolver $activePlayerProfileResolver
    ) {}

    public function index(Request $request, Tournament $tournament): AnonymousResourceCollection
    {
        $query = TournamentPlayer::query()
            ->where('tournament_id', $tournament->id)
            ->with(['playerProfile', 'category', 'checkedInByUser']);

        if ($request->filled('user_id')) {
            $query->where('player_profile_id', (int) $request->integer('user_id'));
        }

        if ($status = $request->string('status')->toString()) {
            $query->where('status', $status);
        }

        if (! is_null($request->query('checked_in'))) {
            $checkedIn = filter_var($request->query('checked_in'), FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);
            if ($checkedIn === true) {
                $query->whereNotNull('checked_in_at');
            } elseif ($checkedIn === false) {
                $query->whereNull('checked_in_at');
            }
        }

        $perPage = (int) $request->integer('per_page', 20);
        $perPage = max(1, min($perPage, 100));

        $players = $query->orderBy('id')->paginate($perPage)->appends($request->query());

        return TournamentPlayerResource::collection($players);
    }

    public function store(StoreTournamentPlayerRequest $request, Tournament $tournament): JsonResponse
    {
        $actor = $request->user();
        abort_if(! $actor, Response::HTTP_UNAUTHORIZED);
        $this->ensureUserCanJoinTournaments($actor);
        $activeProfile = $this->activePlayerProfileResolver->resolveForRequest($request);
        $this->ensureTournamentOpenForRegistration($tournament);

        $isOrganizer = (int) $actor->id === (int) $tournament->organizer_user_id;
        $payload = $request->validated();

        $targetProfileId = isset($payload['user_id']) ? (int) $payload['user_id'] : (int) $activeProfile->id;

        if (! $isOrganizer && $targetProfileId !== (int) $activeProfile->id) {
            abort(Response::HTTP_FORBIDDEN, 'Only organizers can add other users to tournament players.');
        }

        $targetProfile = PlayerProfile::query()->findOrFail($targetProfileId);
        $targetOwner = $targetProfile->owner()->first();
        abort_if(! $targetOwner instanceof User, Response::HTTP_UNPROCESSABLE_ENTITY, 'Selected player profile has no owning account.');
        $this->ensureUserCanJoinTournaments($targetOwner);

        $alreadyJoined = TournamentPlayer::query()
            ->where('tournament_id', $tournament->id)
            ->where('player_profile_id', $targetProfileId)
            ->exists();

        if ($alreadyJoined) {
            throw ValidationException::withMessages([
                'user_id' => ['User already joined this tournament.'],
            ]);
        }

        $payload['tournament_id'] = $tournament->id;
        $payload['user_id'] = $targetOwner->id;
        $payload['player_profile_id'] = $targetProfileId;

        if (! $isOrganizer) {
            unset($payload['status'], $payload['check_in']);

            $registration = $tournament->registration()->first();
            $requiresCheckIn = (bool) ($registration?->require_check_in ?? false);
            $checkInAdminOnly = (bool) ($registration?->check_in_admin_only ?? false);
            $payload['status'] = $requiresCheckIn && $checkInAdminOnly ? 'pending' : 'active';
        } else {
            $payload['status'] = $payload['status'] ?? 'pending';
        }

        if (($payload['check_in'] ?? false) === true) {
            $payload['checked_in_at'] = now();
            $payload['checked_in_by'] = $actor->id;
            if ($payload['status'] === 'pending') {
                $payload['status'] = 'active';
            }
        }

        unset($payload['check_in']);

        $player = TournamentPlayer::query()->create($payload);
        $player->load(['playerProfile', 'category', 'checkedInByUser']);

        return (new TournamentPlayerResource($player))
            ->response()
            ->setStatusCode(Response::HTTP_CREATED);
    }

    public function show(Tournament $tournament, TournamentPlayer $player): TournamentPlayerResource
    {
        $player = $this->resolveTournamentPlayer($tournament, $player);
        $player->load(['playerProfile', 'category', 'checkedInByUser']);

        return new TournamentPlayerResource($player);
    }

    public function update(
        UpdateTournamentPlayerRequest $request,
        Tournament $tournament,
        TournamentPlayer $player
    ): TournamentPlayerResource {
        $actor = $request->user();
        abort_if(! $actor, Response::HTTP_UNAUTHORIZED);

        $isOrganizer = (int) $actor->id === (int) $tournament->organizer_user_id;
        abort_if(! $isOrganizer, Response::HTTP_FORBIDDEN, 'Only organizers can update tournament players.');

        $player = $this->resolveTournamentPlayer($tournament, $player);

        $payload = $request->validated();

        if (($payload['check_in'] ?? false) === true) {
            $payload['checked_in_at'] = now();
            $payload['checked_in_by'] = $actor->id;
            if (! isset($payload['status']) && $player->status === 'pending') {
                $payload['status'] = 'active';
            }
        }

        unset($payload['check_in']);

        $player->fill($payload);
        $player->save();
        $player->load(['playerProfile', 'category', 'checkedInByUser']);

        return new TournamentPlayerResource($player);
    }

    public function destroy(Request $request, Tournament $tournament, TournamentPlayer $player): Response
    {
        $actor = $request->user();
        abort_if(! $actor, Response::HTTP_UNAUTHORIZED);
        $activeProfile = $this->activePlayerProfileResolver->resolveForRequest($request);

        $player = $this->resolveTournamentPlayer($tournament, $player);

        $isOrganizer = (int) $actor->id === (int) $tournament->organizer_user_id;

        if (! $isOrganizer) {
            abort_if(
                (int) $activeProfile->id !== (int) $player->player_profile_id,
                Response::HTTP_FORBIDDEN,
                'Only organizers or the registered player can remove this tournament entry.'
            );

            $this->ensureSelfWithdrawAllowed($tournament, $player);
        }

        $player->delete();

        return response()->noContent();
    }

    public function checkIn(Request $request, Tournament $tournament, TournamentPlayer $player): TournamentPlayerResource
    {
        $actor = $request->user();
        abort_if(! $actor, Response::HTTP_UNAUTHORIZED);
        $activeProfile = $this->activePlayerProfileResolver->resolveForRequest($request);

        $player = $this->resolveTournamentPlayer($tournament, $player);
        abort_if(
            (int) $activeProfile->id !== (int) $player->player_profile_id,
            Response::HTTP_FORBIDDEN,
            'You can only check in your own tournament entry.'
        );

        $registration = $tournament->registration()->first();
        $this->ensureSelfCheckInAllowed($registration);
        $this->ensureCheckInWindowOpen($tournament, $registration);

        $player->checked_in_at = now();
        $player->checked_in_by = $actor->id;

        if ($player->status === 'pending') {
            $player->status = 'active';
        }

        $player->save();
        $player->load(['playerProfile', 'category', 'checkedInByUser']);

        return new TournamentPlayerResource($player);
    }

    public function reassignSeeds(Request $request, Tournament $tournament): AnonymousResourceCollection
    {
        $actor = $request->user();
        abort_if(! $actor, Response::HTTP_UNAUTHORIZED);

        $isOrganizer = (int) $actor->id === (int) $tournament->organizer_user_id;
        abort_if(! $isOrganizer, Response::HTTP_FORBIDDEN, 'Only organizers can reassign player seeds.');

        $randomize = filter_var($request->input('randomize', false), FILTER_VALIDATE_BOOLEAN);

        $players = TournamentPlayer::query()
            ->where('tournament_id', $tournament->id)
            ->orderBy('id')
            ->get();

        if ($players->isEmpty()) {
            return TournamentPlayerResource::collection($players);
        }

        $ids = $players->pluck('id')->toArray();

        if ($randomize) {
            shuffle($ids);
        }

        foreach ($ids as $seed => $playerId) {
            TournamentPlayer::query()
                ->where('id', $playerId)
                ->update(['seed' => $seed + 1]);
        }

        $refreshed = TournamentPlayer::query()
            ->where('tournament_id', $tournament->id)
            ->with(['playerProfile', 'category', 'checkedInByUser'])
            ->orderBy('seed')
            ->get();

        return TournamentPlayerResource::collection($refreshed);
    }

    private function resolveTournamentPlayer(Tournament $tournament, TournamentPlayer $player): TournamentPlayer
    {
        abort_if((int) $player->tournament_id !== (int) $tournament->id, Response::HTTP_NOT_FOUND);

        return $player;
    }

    private function ensureUserCanJoinTournaments(User $user): void
    {
        if ($user->hasAnyRole(['admin', 'moderator'])) {
            abort(Response::HTTP_FORBIDDEN, 'This role cannot join tournaments.');
        }
    }

    private function ensureTournamentOpenForRegistration(Tournament $tournament): void
    {
        if (in_array($tournament->status, ['ongoing', 'completed', 'cancelled'], true)) {
            throw ValidationException::withMessages([
                'status' => ['Registration is closed because this tournament has already started or finished.'],
            ]);
        }

        if ($tournament->starts_at !== null && now()->greaterThanOrEqualTo($tournament->starts_at)) {
            throw ValidationException::withMessages([
                'starts_at' => ['Registration is closed because this tournament has already started.'],
            ]);
        }
    }

    private function ensureSelfWithdrawAllowed(Tournament $tournament, TournamentPlayer $player): void
    {
        if ($player->checked_in_at !== null) {
            throw ValidationException::withMessages([
                'checked_in_at' => ['Checked-in players can no longer withdraw themselves from the tournament.'],
            ]);
        }

        if (in_array($tournament->status, ['ongoing', 'completed', 'cancelled'], true)) {
            throw ValidationException::withMessages([
                'status' => ['You can only withdraw before the tournament starts.'],
            ]);
        }

        if ($tournament->starts_at !== null && now()->greaterThanOrEqualTo($tournament->starts_at)) {
            throw ValidationException::withMessages([
                'starts_at' => ['You can only withdraw before the tournament starts.'],
            ]);
        }
    }

    private function ensureSelfCheckInAllowed(?TournamentRegistration $registration): void
    {
        if (! $registration || ! $registration->require_check_in) {
            throw ValidationException::withMessages([
                'registration' => ['This tournament does not require check-in.'],
            ]);
        }

        if ($registration->check_in_admin_only) {
            throw ValidationException::withMessages([
                'check_in_admin_only' => ['Check-in must be done by an organizer for this tournament.'],
            ]);
        }
    }

    private function ensureCheckInWindowOpen(Tournament $tournament, TournamentRegistration $registration): void
    {
        if ($registration->check_in_closed_at !== null && now()->greaterThanOrEqualTo($registration->check_in_closed_at)) {
            throw ValidationException::withMessages([
                'check_in_closed_at' => ['Check-in is closed for this tournament.'],
            ]);
        }

        if ($tournament->starts_at === null || ! $registration->check_in_duration || $registration->check_in_duration < 1) {
            return;
        }

        $checkInOpensAt = $tournament->starts_at->copy()->subMinutes((int) $registration->check_in_duration);

        if (now()->lt($checkInOpensAt)) {
            throw ValidationException::withMessages([
                'check_in_duration' => ['Check-in is not open yet.'],
            ]);
        }

        if (now()->greaterThanOrEqualTo($tournament->starts_at)) {
            throw ValidationException::withMessages([
                'starts_at' => ['Check-in is closed because the tournament has already started.'],
            ]);
        }
    }
}
