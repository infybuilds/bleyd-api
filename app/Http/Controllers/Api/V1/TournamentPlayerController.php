<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Concerns\AuthorizesTournamentManagement;
use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\StoreGuestTournamentPlayerRequest;
use App\Http\Requests\Api\V1\StoreTournamentPlayerRequest;
use App\Http\Requests\Api\V1\UpdateTournamentPlayerRequest;
use App\Http\Resources\Api\V1\TournamentPlayerResource;
use App\Models\Tournament;
use App\Models\TournamentPlayer;
use App\Models\User;
use App\Models\WalletTransaction;
use App\Services\Auth\ActivePlayerProfileResolver;
use App\Services\Tournament\AddGuestTournamentPlayerService;
use App\Services\Tournament\RegisterTournamentPlayerService;
use App\Services\Tournament\TournamentParticipationGateService;
use App\Services\Wallet\WalletMoney;
use App\Services\Wallet\WalletService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class TournamentPlayerController extends Controller
{
    use AuthorizesTournamentManagement;

    public function __construct(
        private readonly ActivePlayerProfileResolver $activePlayerProfileResolver,
        private readonly AddGuestTournamentPlayerService $addGuestTournamentPlayerService,
        private readonly RegisterTournamentPlayerService $registerTournamentPlayerService,
        private readonly TournamentParticipationGateService $tournamentParticipationGateService,
        private readonly WalletService $walletService,
    ) {}

    public function index(Request $request, Tournament $tournament): AnonymousResourceCollection
    {
        $query = TournamentPlayer::query()
            ->where('tournament_id', $tournament->id)
            ->with(['playerProfile', 'category', 'checkedInByUser', 'walletTransactions']);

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
        $activeProfile = $this->activePlayerProfileResolver->resolveForRequest($request);
        $payload = $request->validated();
        $player = $this->registerTournamentPlayerService->handle(
            tournament: $tournament,
            actor: $actor,
            activeProfile: $activeProfile,
            payload: $payload,
        );

        return (new TournamentPlayerResource($player))
            ->response()
            ->setStatusCode(Response::HTTP_CREATED);
    }

    public function storeGuest(StoreGuestTournamentPlayerRequest $request, Tournament $tournament): JsonResponse
    {
        $actor = $request->user();
        abort_if(! $actor, Response::HTTP_UNAUTHORIZED);

        $player = $this->addGuestTournamentPlayerService->handle(
            tournament: $tournament,
            actor: $actor,
            activeProfile: $this->activePlayerProfileResolver->resolveForRequest($request),
            payload: $request->validated(),
        );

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
        $actor = $this->authorizeTournamentManagement($request, $tournament, 'tournament.player_update', [
            'player_id' => (int) $player->id,
        ]);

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

        $player = $this->resolveTournamentPlayer($tournament, $player);

        if ($player->isGuest()) {
            $this->addGuestTournamentPlayerService->remove(
                tournament: $tournament,
                actor: $actor,
                activeProfile: $this->activePlayerProfileResolver->resolveForRequest($request),
                player: $player,
            );

            return response()->noContent();
        }

        // PRD-28: direct removal is organizer-only. Players self-exit via the withdrawal-request
        // flow (POST .../withdrawal-request → organizer approval), not an instant delete+refund.
        abort_if(
            (int) $actor->id !== (int) $tournament->organizer_user_id,
            Response::HTTP_FORBIDDEN,
            'Players withdraw by requesting approval; only the organizer can remove an entry directly.'
        );

        $this->removeAndRefund($tournament, $player);

        return response()->noContent();
    }

    /**
     * Remove a tournament entry and refund a charged registration in one transaction (PRD-13).
     * Shared by organizer direct removal (destroy) and approved self-withdrawal (PRD-28).
     */
    private function removeAndRefund(Tournament $tournament, TournamentPlayer $player): void
    {
        DB::transaction(function () use ($tournament, $player): void {
            $lockedTournament = Tournament::query()
                ->whereKey($tournament->id)
                ->lockForUpdate()
                ->firstOrFail();
            $lockedPlayer = TournamentPlayer::query()
                ->whereKey($player->id)
                ->lockForUpdate()
                ->firstOrFail();

            abort_if(
                (int) $lockedPlayer->tournament_id !== (int) $lockedTournament->id,
                Response::HTTP_NOT_FOUND,
            );

            $this->ensureRosterRemovalAllowed($lockedTournament);
            $this->refundTournamentRegistrationFeeIfCharged($lockedTournament, $lockedPlayer);
            $lockedPlayer->delete();
        });
    }

    private function ensureRosterRemovalAllowed(Tournament $tournament): void
    {
        if (! in_array($tournament->status, ['draft', 'registration_open', 'registration_closed'], true)) {
            throw ValidationException::withMessages([
                'status' => ['Bladers cannot be removed after the tournament has started.'],
            ]);
        }

        if ($tournament->rounds()->exists() || $tournament->matches()->exists()) {
            throw ValidationException::withMessages([
                'status' => ['Bladers cannot be removed after bracket generation.'],
            ]);
        }
    }

    /**
     * PRD-34: refund a blader's registration fee WITHOUT removing them (goodwill / free admission).
     * Organizer-owner only; reuses the same refund primitive as removal (idempotent — a second
     * refund is a no-op) but keeps the entry, status, and bracket position intact.
     */
    public function refund(Request $request, Tournament $tournament, TournamentPlayer $player): TournamentPlayerResource
    {
        $actor = $request->user();
        abort_if(! $actor, Response::HTTP_UNAUTHORIZED);
        abort_if(
            (int) $actor->id !== (int) $tournament->organizer_user_id,
            Response::HTTP_FORBIDDEN,
            'Only the tournament organizer can refund a blader.'
        );

        $player = $this->resolveTournamentPlayer($tournament, $player);
        $this->ensureRegisteredParticipant($player);

        $player = DB::transaction(function () use ($tournament, $player): TournamentPlayer {
            $lockedTournament = Tournament::query()
                ->whereKey($tournament->id)
                ->lockForUpdate()
                ->firstOrFail();
            $lockedPlayer = TournamentPlayer::query()
                ->whereKey($player->id)
                ->lockForUpdate()
                ->firstOrFail();

            abort_if(
                (int) $lockedPlayer->tournament_id !== (int) $lockedTournament->id,
                Response::HTTP_NOT_FOUND,
            );

            $this->ensureRegisteredParticipant($lockedPlayer);
            $this->ensureRegistrationRefundAllowed($lockedTournament);
            $this->refundTournamentRegistrationFeeIfCharged($lockedTournament, $lockedPlayer);

            return $lockedPlayer;
        });

        $player->load(['playerProfile', 'category', 'checkedInByUser', 'walletTransactions']);

        return new TournamentPlayerResource($player);
    }

    private function ensureRegistrationRefundAllowed(Tournament $tournament): void
    {
        if (! in_array($tournament->status, ['draft', 'registration_open', 'registration_closed'], true)) {
            throw ValidationException::withMessages([
                'status' => ['Registration fees cannot be refunded after the tournament has started.'],
            ]);
        }

        if ($tournament->rounds()->exists() || $tournament->matches()->exists()) {
            throw ValidationException::withMessages([
                'status' => ['Registration fees cannot be refunded after bracket generation.'],
            ]);
        }
    }

    /**
     * PRD-28: a player requests to withdraw from their own entry. Creates a pending request
     * (no removal, no refund) that the organizer must approve. Idempotent while already requested.
     */
    public function requestWithdrawal(Request $request, Tournament $tournament, TournamentPlayer $player): TournamentPlayerResource
    {
        $actor = $request->user();
        abort_if(! $actor, Response::HTTP_UNAUTHORIZED);
        $activeProfile = $this->activePlayerProfileResolver->resolveForRequest($request);

        $player = $this->resolveTournamentPlayer($tournament, $player);
        $this->ensureRegisteredParticipant($player);

        abort_if(
            (int) $activeProfile->id !== (int) $player->player_profile_id,
            Response::HTTP_FORBIDDEN,
            'You can only request withdrawal for your own tournament entry.'
        );

        $validated = $request->validate(['reason' => ['nullable', 'string', 'max:500']]);

        if ($player->withdrawal_status !== TournamentPlayer::WITHDRAWAL_REQUESTED) {
            $this->tournamentParticipationGateService->ensureSelfWithdrawAllowed($tournament, $player);

            $player->withdrawal_status = TournamentPlayer::WITHDRAWAL_REQUESTED;
            $player->withdrawal_requested_at = now();
            $player->withdrawal_reason = $validated['reason'] ?? null;
            $player->withdrawal_reviewed_by = null;
            $player->withdrawal_reviewed_at = null;
            $player->save();
        }

        $player->load(['playerProfile', 'category', 'checkedInByUser']);

        return new TournamentPlayerResource($player);
    }

    /**
     * PRD-28: a player cancels their own still-pending withdrawal request.
     */
    public function cancelWithdrawalRequest(Request $request, Tournament $tournament, TournamentPlayer $player): TournamentPlayerResource
    {
        $actor = $request->user();
        abort_if(! $actor, Response::HTTP_UNAUTHORIZED);
        $activeProfile = $this->activePlayerProfileResolver->resolveForRequest($request);

        $player = $this->resolveTournamentPlayer($tournament, $player);
        $this->ensureRegisteredParticipant($player);

        abort_if(
            (int) $activeProfile->id !== (int) $player->player_profile_id,
            Response::HTTP_FORBIDDEN,
            'You can only cancel your own withdrawal request.'
        );

        if ($player->withdrawal_status === TournamentPlayer::WITHDRAWAL_REQUESTED) {
            $player->withdrawal_status = TournamentPlayer::WITHDRAWAL_NONE;
            $player->withdrawal_requested_at = null;
            $player->withdrawal_reason = null;
            $player->save();
        }

        $player->load(['playerProfile', 'category', 'checkedInByUser']);

        return new TournamentPlayerResource($player);
    }

    /**
     * PRD-28: the tournament organizer approves a pending withdrawal — removes the player and
     * refunds a charged registration (reuses the PRD-13 path). Only before the tournament starts.
     */
    public function approveWithdrawal(Request $request, Tournament $tournament, TournamentPlayer $player): Response
    {
        $actor = $request->user();
        abort_if(! $actor, Response::HTTP_UNAUTHORIZED);
        abort_if(
            (int) $actor->id !== (int) $tournament->organizer_user_id,
            Response::HTTP_FORBIDDEN,
            'Only the tournament organizer can approve a withdrawal request.'
        );

        $player = $this->resolveTournamentPlayer($tournament, $player);
        $this->ensureRegisteredParticipant($player);

        if ($player->withdrawal_status !== TournamentPlayer::WITHDRAWAL_REQUESTED) {
            throw ValidationException::withMessages([
                'withdrawal_status' => ['Only a pending withdrawal request can be approved.'],
            ]);
        }

        // Refund only pre-start / pre-check-in (consistent with the self-withdraw window).
        $this->tournamentParticipationGateService->ensureSelfWithdrawAllowed($tournament, $player);

        $this->removeAndRefund($tournament, $player);

        return response()->noContent();
    }

    /**
     * PRD-28: the tournament organizer declines a pending withdrawal — the player stays active.
     */
    public function declineWithdrawal(Request $request, Tournament $tournament, TournamentPlayer $player): TournamentPlayerResource
    {
        $actor = $request->user();
        abort_if(! $actor, Response::HTTP_UNAUTHORIZED);
        abort_if(
            (int) $actor->id !== (int) $tournament->organizer_user_id,
            Response::HTTP_FORBIDDEN,
            'Only the tournament organizer can decline a withdrawal request.'
        );

        $player = $this->resolveTournamentPlayer($tournament, $player);
        $this->ensureRegisteredParticipant($player);

        if ($player->withdrawal_status !== TournamentPlayer::WITHDRAWAL_REQUESTED) {
            throw ValidationException::withMessages([
                'withdrawal_status' => ['Only a pending withdrawal request can be declined.'],
            ]);
        }

        $player->withdrawal_status = TournamentPlayer::WITHDRAWAL_DECLINED;
        $player->withdrawal_reviewed_by = $actor->id;
        $player->withdrawal_reviewed_at = now();
        $player->save();

        $player->load(['playerProfile', 'category', 'checkedInByUser']);

        return new TournamentPlayerResource($player);
    }

    /**
     * Auto-refund a paid tournament registration when the player is removed or self-withdraws
     * (PRD-13). Reverses the exact original debit if one exists; a free/legacy/uncharged join
     * or an already-refunded entry is a no-op.
     */
    private function refundTournamentRegistrationFeeIfCharged(Tournament $tournament, TournamentPlayer $player): void
    {
        $originalDebit = WalletTransaction::query()
            ->where('source_type', TournamentPlayer::class)
            ->where('source_id', $player->id)
            ->where('category', WalletTransaction::CATEGORY_TOURNAMENT_REGISTRATION)
            ->where('type', WalletTransaction::TYPE_DEBIT)
            ->orderByDesc('id')
            ->first();

        if (! $originalDebit instanceof WalletTransaction) {
            return;
        }

        $alreadyRefunded = WalletTransaction::query()
            ->where('source_type', TournamentPlayer::class)
            ->where('source_id', $player->id)
            ->where('category', WalletTransaction::CATEGORY_TOURNAMENT_REGISTRATION_REFUND)
            ->exists();

        if ($alreadyRefunded) {
            return;
        }

        $originalPayer = User::query()->find((int) $originalDebit->user_id);
        $organizer = User::query()->find((int) $tournament->organizer_user_id);

        if (! $originalPayer instanceof User || ! $organizer instanceof User) {
            return;
        }

        $this->walletService->refundTournamentRegistrationFee(
            originalPayer: $originalPayer,
            originalRecipient: $organizer,
            amountMinor: (int) $originalDebit->amount_bz_minor,
            sourceType: TournamentPlayer::class,
            sourceId: $player->id,
            notes: 'Tournament registration refund on player removal.',
        );
    }

    public function checkIn(Request $request, Tournament $tournament, TournamentPlayer $player): TournamentPlayerResource
    {
        $actor = $request->user();
        abort_if(! $actor, Response::HTTP_UNAUTHORIZED);
        $activeProfile = $this->activePlayerProfileResolver->resolveForRequest($request);

        $player = $this->resolveTournamentPlayer($tournament, $player);
        $this->ensureRegisteredParticipant($player);
        abort_if(
            (int) $activeProfile->id !== (int) $player->player_profile_id,
            Response::HTTP_FORBIDDEN,
            'You can only check in your own tournament entry.'
        );

        $registration = $tournament->registration()->first();
        $this->tournamentParticipationGateService->ensureSelfCheckInAllowed($registration);
        $this->tournamentParticipationGateService->ensureCheckInWindowOpen($tournament, $registration);

        $player->checked_in_at = now();
        $player->checked_in_by = $actor->id;

        if ($player->status === 'pending') {
            $player->status = 'active';
        }

        $player->save();
        $player->load(['playerProfile', 'category', 'checkedInByUser']);

        return new TournamentPlayerResource($player);
    }

    /**
     * Organizer approves a pending (requested) player (PRD-17). For a paid tournament the fee
     * is charged on approval (fails loudly if the payer's wallet cannot cover it).
     */
    public function approve(Request $request, Tournament $tournament, TournamentPlayer $player): TournamentPlayerResource
    {
        $actor = $this->authorizeTournamentManagement($request, $tournament, 'tournament.player_approve', [
            'player_id' => (int) $player->id,
        ]);

        $player = $this->resolveTournamentPlayer($tournament, $player);
        $this->ensureRegisteredParticipant($player);

        if ($player->status !== 'pending') {
            throw ValidationException::withMessages([
                'status' => ['Only pending players can be approved.'],
            ]);
        }

        $this->chargeAndActivatePendingPlayer($tournament, $player, $actor, 'Tournament registration fee (approved).');

        $player->load(['playerProfile', 'category', 'checkedInByUser']);

        return new TournamentPlayerResource($player);
    }

    /**
     * The invited user accepts an organizer-created invite of their own profile (PRD-11-B).
     * Accepting charges the invited user's wallet (fails loudly if unfunded) and activates the
     * entry. Declining is the player self-withdraw path (destroy) — nothing was charged, so
     * nothing to refund.
     */
    public function accept(Request $request, Tournament $tournament, TournamentPlayer $player): TournamentPlayerResource
    {
        $actor = $request->user();
        abort_if(! $actor, Response::HTTP_UNAUTHORIZED);

        $player = $this->resolveTournamentPlayer($tournament, $player);
        $this->ensureRegisteredParticipant($player);

        abort_if(
            (int) $player->user_id !== (int) $actor->id,
            Response::HTTP_FORBIDDEN,
            'You can only accept an invite for your own profile.'
        );

        if ($player->status !== 'pending') {
            throw ValidationException::withMessages([
                'status' => ['Only pending invites can be accepted.'],
            ]);
        }

        $this->chargeAndActivatePendingPlayer($tournament, $player, $actor, 'Tournament registration fee (invite accepted).');

        $player->load(['playerProfile', 'category', 'checkedInByUser']);

        return new TournamentPlayerResource($player);
    }

    /**
     * Charge the invited/joining user (the profile owner) for a paid tournament — idempotent,
     * fails loudly if the payer cannot cover it — and activate the entry. Shared by organizer
     * approval (PRD-17) and invited-user acceptance (PRD-11-B).
     */
    private function chargeAndActivatePendingPlayer(
        Tournament $tournament,
        TournamentPlayer $player,
        User $actor,
        string $notes,
    ): void {
        $registration = $tournament->registration()->first();

        DB::transaction(function () use ($tournament, $player, $registration, $actor, $notes): void {
            if (($registration?->require_payment ?? false) === true) {
                $alreadyCharged = WalletTransaction::query()
                    ->where('source_type', TournamentPlayer::class)
                    ->where('source_id', $player->id)
                    ->where('category', WalletTransaction::CATEGORY_TOURNAMENT_REGISTRATION)
                    ->exists();

                if (! $alreadyCharged) {
                    $feeMinor = WalletMoney::decimalToMinor((string) ($registration->fee_amount ?? '0'));
                    if ($feeMinor <= 0) {
                        throw ValidationException::withMessages([
                            'fee_amount' => ['Paid tournaments must define a registration fee greater than zero.'],
                        ]);
                    }

                    // PRD-29: on approval, attribute the charge to the child profile if a child joined.
                    $initiatingProfile = $player->playerProfile()->first();
                    $initiatingProfileId = $initiatingProfile?->kind === 'child' ? (int) $initiatingProfile->id : null;

                    $this->walletService->transferTournamentRegistrationFee(
                        payer: User::query()->findOrFail((int) $player->user_id),
                        recipient: User::query()->findOrFail((int) $tournament->organizer_user_id),
                        amountMinor: $feeMinor,
                        sourceType: TournamentPlayer::class,
                        sourceId: $player->id,
                        notes: $notes,
                        initiatingProfileId: $initiatingProfileId,
                    );
                }
            }

            $player->status = 'active';
            if ($player->checked_in_at === null && ! (bool) ($registration?->require_check_in ?? false)) {
                $player->checked_in_at = now();
                $player->checked_in_by = $actor->id;
            }
            $player->save();
        });
    }

    /**
     * Organizer declines a pending (requested) player (PRD-17). No charge occurred, so nothing
     * to refund; the entry is marked denied.
     */
    public function decline(Request $request, Tournament $tournament, TournamentPlayer $player): TournamentPlayerResource
    {
        $this->authorizeTournamentManagement($request, $tournament, 'tournament.player_decline', [
            'player_id' => (int) $player->id,
        ]);

        $player = $this->resolveTournamentPlayer($tournament, $player);
        $this->ensureRegisteredParticipant($player);

        if ($player->status !== 'pending') {
            throw ValidationException::withMessages([
                'status' => ['Only pending players can be declined.'],
            ]);
        }

        $player->status = 'denied';
        $player->save();
        $player->load(['playerProfile', 'category', 'checkedInByUser']);

        return new TournamentPlayerResource($player);
    }

    public function reassignSeeds(Request $request, Tournament $tournament): AnonymousResourceCollection
    {
        $this->authorizeTournamentManagement($request, $tournament, 'tournament.reassign_seeds');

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

    private function ensureRegisteredParticipant(TournamentPlayer $player): void
    {
        if ($player->isGuest()) {
            throw ValidationException::withMessages([
                'participant_type' => ['This action is only available to registered Bleyd players.'],
            ]);
        }
    }
}
