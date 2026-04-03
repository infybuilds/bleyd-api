<?php

namespace App\Services\Tournament;

use App\Models\PlayerProfile;
use App\Models\Tournament;
use App\Models\TournamentPlayer;
use App\Models\TournamentRegistration;
use App\Models\User;
use Illuminate\Http\Response;
use Illuminate\Http\UploadedFile;
use Illuminate\Validation\ValidationException;

class RegisterTournamentPlayerService
{
    public function __construct(
        private readonly TournamentParticipationGateService $tournamentParticipationGateService,
    ) {}

    /**
     * @param  array<string, mixed>  $payload
     */
    public function handle(
        Tournament $tournament,
        User $actor,
        PlayerProfile $activeProfile,
        array $payload,
        ?UploadedFile $paymentProofUpload = null,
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

        $paymentProofPath = $this->resolvePaymentProofPath(
            tournament: $tournament,
            targetProfileId: $targetProfileId,
            paymentProofUpload: $paymentProofUpload,
            existingPath: $payload['payment_proof_path'] ?? null,
        );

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
        $payload['payment_proof_path'] = $paymentProofPath;
        unset($payload['payment_proof_file']);

        if (! $isOrganizer) {
            unset($payload['status'], $payload['check_in']);

            $this->ensurePaymentProofProvided($registration, $paymentProofPath);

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
        $this->tournamentParticipationGateService->ensureTournamentOpenForRegistration($tournament);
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

    private function ensurePaymentProofProvided(
        ?TournamentRegistration $registration,
        ?string $paymentProofPath,
    ): void {
        if (($registration?->require_payment ?? false) !== true) {
            return;
        }

        if (is_string($paymentProofPath) && trim($paymentProofPath) !== '') {
            return;
        }

        throw ValidationException::withMessages([
            'payment_proof_file' => ['Payment proof is required for paid tournaments.'],
        ]);
    }

    private function resolvePaymentProofPath(
        Tournament $tournament,
        int $targetProfileId,
        ?UploadedFile $paymentProofUpload,
        mixed $existingPath,
    ): ?string {
        if ($paymentProofUpload instanceof UploadedFile) {
            return $paymentProofUpload->store(
                "tournament-payment-proofs/{$tournament->id}/{$targetProfileId}",
                'public',
            );
        }

        if (! is_string($existingPath)) {
            return null;
        }

        $normalized = trim($existingPath);

        return $normalized !== '' ? $normalized : null;
    }
}
