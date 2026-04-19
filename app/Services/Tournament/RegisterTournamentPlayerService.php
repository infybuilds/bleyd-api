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
        $isSelfJoin = $this->isSelfJoinRegistration(
            actor: $actor,
            activeProfile: $activeProfile,
            targetOwner: $targetOwner,
            targetProfileId: $targetProfileId,
        );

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
            $payload['status'] = $this->resolveSelfJoinStatus($registration);
        } elseif ($isSelfJoin) {
            unset($payload['status'], $payload['check_in']);

            $payload['status'] = $this->resolveSelfJoinStatus($registration);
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

        if (
            ($payload['status'] ?? '') === 'active'
            && ! isset($payload['checked_in_at'])
            && ! (bool) ($registration?->require_check_in ?? false)
        ) {
            $payload['checked_in_at'] = now();
            $payload['checked_in_by'] = $actor->id;
        }

        $legacyProfilelessPlayer = $this->findLegacyProfilelessAccountEntry(
            tournament: $tournament,
            targetOwner: $targetOwner,
            targetProfile: $targetProfile,
        );

        unset($payload['check_in']);

        $player = $legacyProfilelessPlayer instanceof TournamentPlayer
            ? $this->reconcileLegacyProfilelessAccountEntry(
                legacyPlayer: $legacyProfilelessPlayer,
                payload: $payload,
            )
            : TournamentPlayer::query()->create($payload);
        $player->load(['playerProfile', 'category', 'checkedInByUser']);

        return $player;
    }

    private function findLegacyProfilelessAccountEntry(
        Tournament $tournament,
        User $targetOwner,
        PlayerProfile $targetProfile,
    ): ?TournamentPlayer {
        if ((int) ($targetProfile->user_id ?? 0) !== (int) $targetOwner->id) {
            return null;
        }

        if ($targetProfile->child_profile_id !== null) {
            return null;
        }

        return TournamentPlayer::query()
            ->where('tournament_id', $tournament->id)
            ->where('user_id', $targetOwner->id)
            ->whereNull('player_profile_id')
            ->first();
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function reconcileLegacyProfilelessAccountEntry(
        TournamentPlayer $legacyPlayer,
        array $payload,
    ): TournamentPlayer {
        $legacyPlayer->player_profile_id = (int) $payload['player_profile_id'];

        if ($legacyPlayer->category_id === null && isset($payload['category_id'])) {
            $legacyPlayer->category_id = is_numeric($payload['category_id']) ? (int) $payload['category_id'] : null;
        }

        if (
            $legacyPlayer->payment_proof_path === null
            && isset($payload['payment_proof_path'])
            && is_string($payload['payment_proof_path'])
        ) {
            $normalizedPaymentProofPath = trim($payload['payment_proof_path']);
            $legacyPlayer->payment_proof_path = $normalizedPaymentProofPath !== '' ? $normalizedPaymentProofPath : null;
        }

        if (
            $legacyPlayer->checked_in_at === null
            && isset($payload['status'])
            && is_string($payload['status'])
        ) {
            $normalizedStatus = trim($payload['status']);
            if ($normalizedStatus !== '') {
                $legacyPlayer->status = $normalizedStatus;
            }
        }

        if (isset($payload['checked_in_at'])) {
            $legacyPlayer->checked_in_at = $payload['checked_in_at'];
        }

        if (isset($payload['checked_in_by']) && is_numeric($payload['checked_in_by'])) {
            $legacyPlayer->checked_in_by = (int) $payload['checked_in_by'];
        }

        $legacyPlayer->save();

        return $legacyPlayer;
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

    private function isSelfJoinRegistration(
        User $actor,
        PlayerProfile $activeProfile,
        User $targetOwner,
        int $targetProfileId,
    ): bool {
        return (int) $targetOwner->id === (int) $actor->id
            && $targetProfileId === (int) $activeProfile->id;
    }

    private function resolveSelfJoinStatus(?TournamentRegistration $registration): string
    {
        return (bool) ($registration?->require_check_in ?? false) ? 'pending' : 'active';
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
