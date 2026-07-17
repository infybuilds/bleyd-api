<?php

namespace App\Services\Tournament;

use App\Models\PlayerProfile;
use App\Models\Tournament;
use App\Models\TournamentPlayer;
use App\Models\TournamentRegistration;
use App\Models\User;
use App\Services\Wallet\WalletMoney;
use App\Services\Wallet\WalletService;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class RegisterTournamentPlayerService
{
    public function __construct(
        private readonly TournamentParticipationGateService $tournamentParticipationGateService,
        private readonly WalletService $walletService,
    ) {}

    /**
     * @param  array<string, mixed>  $payload
     */
    public function handle(
        Tournament $tournament,
        User $actor,
        PlayerProfile $activeProfile,
        array $payload,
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

        // PRD-11-B: the paid-join charge is based on OWNERSHIP, not which profile is
        // "active". Whenever the actor owns the joined profile (their own account or their
        // own child), the actor's wallet is charged — regardless of the active profile or
        // whether the child id arrived via header or body.
        $actorOwnsTarget = (int) $targetOwner->id === (int) $actor->id;

        $alreadyJoined = TournamentPlayer::query()
            ->where('tournament_id', $tournament->id)
            ->where('player_profile_id', $targetProfileId)
            ->exists();

        if ($alreadyJoined) {
            throw ValidationException::withMessages([
                'user_id' => ['User already joined this tournament.'],
            ]);
        }

        $normalizedTargetName = TournamentPlayer::normalizeDisplayName((string) $targetProfile->blader_name);
        $guestNameConflict = TournamentPlayer::query()
            ->where('tournament_id', $tournament->id)
            ->where('participant_type', TournamentPlayer::PARTICIPANT_GUEST)
            ->where('guest_blader_name_normalized', $normalizedTargetName)
            ->exists();

        if ($guestNameConflict) {
            throw ValidationException::withMessages([
                'user_id' => ['That blader name is already used by a guest in this tournament.'],
            ]);
        }

        $payload['tournament_id'] = $tournament->id;
        $payload['user_id'] = $targetOwner->id;
        $payload['player_profile_id'] = $targetProfileId;
        $payload['participant_type'] = TournamentPlayer::PARTICIPANT_REGISTERED;
        unset($payload['payment_proof_file'], $payload['payment_proof_path']);

        if (! $isOrganizer) {
            unset($payload['status'], $payload['check_in']);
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

        // PRD-29: attribute a child-initiated charge to the child profile (money still debits the
        // parent's shared wallet). Only child profiles carry this snapshot; adults stay parent/self.
        $initiatingProfileId = $targetProfile->kind === 'child' ? (int) $targetProfile->id : null;

        return DB::transaction(function () use (
            $actorOwnsTarget,
            $initiatingProfileId,
            $legacyProfilelessPlayer,
            $payload,
            $registration,
            $targetOwner,
            $targetProfile,
            $tournament
        ): TournamentPlayer {
            Tournament::query()->whereKey($tournament->id)->lockForUpdate()->firstOrFail();
            $this->ensureTournamentHasCapacity($tournament);

            $guestNameConflict = TournamentPlayer::query()
                ->where('tournament_id', $tournament->id)
                ->where('participant_type', TournamentPlayer::PARTICIPANT_GUEST)
                ->where(
                    'guest_blader_name_normalized',
                    TournamentPlayer::normalizeDisplayName((string) $targetProfile->blader_name),
                )
                ->exists();

            if ($guestNameConflict) {
                throw ValidationException::withMessages([
                    'user_id' => ['That blader name is already used by a guest in this tournament.'],
                ]);
            }

            $player = $legacyProfilelessPlayer instanceof TournamentPlayer
                ? $this->reconcileLegacyProfilelessAccountEntry(
                    legacyPlayer: $legacyProfilelessPlayer,
                    payload: $payload,
                )
                : TournamentPlayer::query()->create($payload);

            // PRD-17: when approval is required the fee is charged on approval, not at join.
            $chargeAtJoin = $actorOwnsTarget
                && ($registration?->require_payment ?? false) === true
                && ($registration?->require_approval ?? false) !== true;

            if ($chargeAtJoin) {
                $feeAmountMinor = WalletMoney::decimalToMinor((string) ($registration->fee_amount ?? '0'));
                if ($feeAmountMinor <= 0) {
                    throw ValidationException::withMessages([
                        'fee_amount' => ['Paid tournaments must define a registration fee greater than zero.'],
                    ]);
                }

                $this->walletService->transferTournamentRegistrationFee(
                    payer: $targetOwner,
                    recipient: User::query()->findOrFail($tournament->organizer_user_id),
                    amountMinor: $feeAmountMinor,
                    sourceType: TournamentPlayer::class,
                    sourceId: $player->id,
                    notes: 'Tournament registration fee.',
                    initiatingProfileId: $initiatingProfileId,
                );
            }

            $player->load(['playerProfile', 'category', 'checkedInByUser']);

            return $player;
        });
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
        // PRD-17: an approval-gated join starts as pending (requested) until the organizer
        // approves; check-in-required joins are also pending.
        $requiresApproval = (bool) ($registration?->require_approval ?? false);
        $requiresCheckIn = (bool) ($registration?->require_check_in ?? false);

        return $requiresApproval || $requiresCheckIn ? 'pending' : 'active';
    }
}
