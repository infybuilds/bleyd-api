<?php

namespace App\Services\Tournament;

use App\Models\PlayerProfile;
use App\Models\Tournament;
use App\Models\TournamentPlayer;
use App\Models\TournamentRegistration;
use App\Models\User;
use Illuminate\Http\Response;
use Illuminate\Validation\ValidationException;

class RegisterTournamentPlayerService
{
    /**
     * @param  array<string, mixed>  $payload
     */
    public function handle(
        Tournament $tournament,
        User $actor,
        PlayerProfile $activeProfile,
        array $payload
    ): TournamentPlayer {
        $this->ensureUserCanJoinTournaments($actor);
        $this->ensureTournamentOpenForRegistration($tournament);

        $isOrganizer = (int) $actor->id === (int) $tournament->organizer_user_id;
        $registration = $tournament->registration()->first();

        $this->ensureTournamentHasCapacity($tournament);
        if (! $isOrganizer) {
            $this->ensureSelfSignupAllowed($registration);
        }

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

    private function ensureSelfSignupAllowed(?TournamentRegistration $registration): void
    {
        $registrationType = is_string($registration?->registration_type)
            ? strtolower(trim($registration->registration_type))
            : 'open_signup';

        if ($registrationType !== 'open_signup') {
            throw ValidationException::withMessages([
                'registration_type' => ['This tournament is in manual registration mode. Only organizers can add players.'],
            ]);
        }
    }

    private function ensureTournamentHasCapacity(Tournament $tournament): void
    {
        $maxPlayers = (int) ($tournament->max_players ?? 0);
        if ($maxPlayers <= 0) {
            return;
        }

        $currentPlayersCount = (int) TournamentPlayer::query()
            ->where('tournament_id', $tournament->id)
            ->count();

        if ($currentPlayersCount >= $maxPlayers) {
            throw ValidationException::withMessages([
                'max_players' => ['Tournament is already full.'],
            ]);
        }
    }
}
