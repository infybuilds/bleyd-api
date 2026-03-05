<?php

namespace App\Http\Controllers\Api\V1;

use App\Events\Incident\IncidentReportSubmitted;
use App\Events\DuelStateUpdated;
use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\IndexDuelHistoryRequest;
use App\Http\Requests\Api\V1\ReportBattleIncidentRequest;
use App\Http\Requests\Api\V1\StoreBattleChallengeRequest;
use App\Http\Requests\Api\V1\SubmitBattleResultRequest;
use App\Http\Resources\Api\V1\BattleResource;
use App\Http\Resources\Api\V1\DuelHistoryResource;
use App\Models\Battle;
use App\Models\IncidentReport;
use App\Models\User;
use App\Services\Battle\BattleFinalizationService;
use App\Services\Battle\BattleInviteTokenService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Validation\ValidationException;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Throwable;

class BattleController extends Controller
{
    private const CANCEL_GRACE_SECONDS = 150;
    private const PENDING_CHALLENGE_TTL_SECONDS = 60;
    private const READY_DUEL_TTL_SECONDS = 60;
    private const UNRESOLVED_FINALIZING_TTL_SECONDS = 1800;
    private const RESULT_CONFLICT_THRESHOLD = 3;
    private const DUEL_CURRENT_CACHE_TTL_SECONDS = 15;
    private const DUEL_EXPIRY_MAINTENANCE_INTERVAL_SECONDS = 30;
    private const DUEL_STREAM_VERSION_TTL_SECONDS = 21600;
    private const DUEL_STREAM_DURATION_SECONDS = 55;
    private const DUEL_STREAM_HEARTBEAT_SECONDS = 20;

    public function __construct(
        private readonly BattleInviteTokenService $inviteTokens,
        private readonly BattleFinalizationService $finalizer
    )
    {
    }

    public function invite(Request $request): JsonResponse
    {
        $user = $request->user();
        abort_if(! $user, Response::HTTP_UNAUTHORIZED);

        $this->ensureUserCanBattle($user);

        $token = $this->inviteTokens->issueFor($user);

        return response()->json([
            'data' => [
                'invite_token' => $token,
                'invite_url' => url('/').'?duel_invite='.$token,
                'username' => $user->username,
            ],
        ]);
    }

    public function store(StoreBattleChallengeRequest $request): JsonResponse
    {
        $challenger = $request->user();
        abort_if(! $challenger, Response::HTTP_UNAUTHORIZED);
        $this->ensureUserCanBattle($challenger);

        $target = $this->resolveTargetUser($request);
        $this->ensureUserCanBattle($target);

        if ((int) $target->id === (int) $challenger->id) {
            throw ValidationException::withMessages([
                'username' => ['You cannot challenge yourself.'],
            ]);
        }

        $this->expireStalePendingBattlesForUsers([(int) $challenger->id, (int) $target->id]);
        $this->expireStaleReadyBattlesForUsers([(int) $challenger->id, (int) $target->id]);
        $this->expireStaleUnresolvedFinalizingBattlesForUsers([(int) $challenger->id, (int) $target->id]);

        $existingBattle = Battle::query()
            ->whereIn('status', ['pending', 'ready', 'ongoing', 'finalizing'])
            ->where(function ($query) use ($challenger, $target): void {
                $query
                    ->whereIn('user_id', [$challenger->id, $target->id])
                    ->orWhereIn('challenger_id', [$challenger->id, $target->id]);
            })
            ->first();

        if ($existingBattle) {
            throw ValidationException::withMessages([
                'duel' => ['One of the users already has an active 1v1 duel challenge.'],
            ]);
        }

        $battle = Battle::query()->create([
            'user_id' => $target->id,
            'challenger_id' => $challenger->id,
            'battle_code' => $this->generateUniqueBattleCode(),
            'status' => 'pending',
            'mode' => $this->resolveDuelMode($request),
        ]);
        $this->refreshDuelRealtimeStateForUsers([(int) $target->id, (int) $challenger->id]);

        $battle->load(['user', 'challenger', 'winnerUser', 'loserUser']);

        return (new BattleResource($battle))
            ->response()
            ->setStatusCode(Response::HTTP_CREATED);
    }

    public function current(Request $request): JsonResponse
    {
        $user = $request->user();
        abort_if(! $user, Response::HTTP_UNAUTHORIZED);
        $this->ensureUserCanBattle($user);
        $this->runDuelExpiryMaintenanceForUsers([(int) $user->id]);

        return response()->json([
            'data' => $this->resolveCurrentBattlePayload($user),
        ]);
    }

    public function stream(Request $request): StreamedResponse
    {
        $user = $request->user();
        abort_if(! $user, Response::HTTP_UNAUTHORIZED);
        $this->ensureUserCanBattle($user);

        if ($this->isSingleWorkerCliServer()) {
            abort(
                Response::HTTP_CONFLICT,
                'Duel stream is unavailable on single-worker php artisan serve. Use polling fallback or start with PHP_CLI_SERVER_WORKERS>=2.'
            );
        }

        $userId = (int) $user->id;
        $lastEventId = max(0, (int) $request->header('Last-Event-ID', '0'));

        return response()->stream(function () use ($user, $userId, $lastEventId): void {
            ignore_user_abort(true);
            set_time_limit(0);

            $streamStartedAt = now();
            $lastHeartbeatAt = now();
            $sentVersion = $lastEventId;
            $initialVersion = max($sentVersion, $this->readDuelStreamVersion($userId));

            $this->emitDuelSseEvent(
                event: 'duel.state',
                id: $initialVersion,
                payload: $this->buildDuelStreamPayload($user)
            );

            while (! connection_aborted()) {
                if (now()->diffInSeconds($streamStartedAt) >= $this->duelStreamDurationSeconds()) {
                    break;
                }

                $currentVersion = $this->readDuelStreamVersion($userId);
                if ($currentVersion > $sentVersion) {
                    $sentVersion = $currentVersion;
                    $this->emitDuelSseEvent(
                        event: 'duel.state',
                        id: $sentVersion,
                        payload: $this->buildDuelStreamPayload($user)
                    );
                    $lastHeartbeatAt = now();
                    usleep(250000);
                    continue;
                }

                if (now()->diffInSeconds($lastHeartbeatAt) >= self::DUEL_STREAM_HEARTBEAT_SECONDS) {
                    echo ": heartbeat\n\n";
                    $this->flushSseBuffer();
                    $lastHeartbeatAt = now();
                }

                usleep(1000000);
            }
        }, Response::HTTP_OK, [
            'Content-Type' => 'text/event-stream',
            'Cache-Control' => 'no-cache, no-transform',
            'Connection' => 'keep-alive',
            'X-Accel-Buffering' => 'no',
        ]);
    }

    public function history(IndexDuelHistoryRequest $request): AnonymousResourceCollection
    {
        $user = $request->user();
        abort_if(! $user, Response::HTTP_UNAUTHORIZED);
        $this->ensureUserCanBattle($user);

        $filters = $request->validated();
        $query = Battle::query()
            ->select('battles.*')
            ->with(['user', 'challenger', 'winnerUser', 'loserUser'])
            ->where(function ($builder) use ($user): void {
                $builder->where('user_id', $user->id)
                    ->orWhere('challenger_id', $user->id);
            })
            ->selectSub(function ($sub) use ($user): void {
                $sub->from('ranking_history as rh')
                    ->join('ranking_boards as rb', 'rb.id', '=', 'rh.leaderboard_id')
                    ->join('ranking_types as rt', 'rt.id', '=', 'rb.ruleset_id')
                    ->select('rh.points_delta')
                    ->whereColumn('rh.source_id', 'battles.id')
                    ->where('rh.source_type', 'battle')
                    ->where('rh.user_id', (int) $user->id)
                    ->where('rb.scope_level', 'global')
                    ->where('rt.code', 'duel_ranking')
                    ->limit(1);
            }, 'actor_points_delta');

        if (array_key_exists('status', $filters)) {
            $query->where('status', (string) $filters['status']);
        }

        $history = $query
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->paginate(max(1, min((int) ($filters['per_page'] ?? 20), 100)))
            ->appends($request->query());

        return DuelHistoryResource::collection($history);
    }

    public function accept(Request $request, Battle $battle): BattleResource
    {
        $user = $request->user();
        abort_if(! $user, Response::HTTP_UNAUTHORIZED);
        $this->ensureUserCanBattle($user);

        abort_if((int) $battle->user_id !== (int) $user->id, Response::HTTP_FORBIDDEN, 'Only the challenged user can accept.');

        if ($battle->status !== 'pending') {
            throw ValidationException::withMessages([
                'status' => ['Only pending battles can be accepted.'],
            ]);
        }

        $battle->status = 'ready';
        $battle->started_at = null;
        $battle->result_conflict_count = 0;
        $battle->save();
        $this->refreshDuelRealtimeStateForBattle($battle);
        $battle->load(['user', 'challenger', 'winnerUser', 'loserUser']);

        return new BattleResource($battle);
    }

    public function start(Request $request, Battle $battle): BattleResource
    {
        $user = $request->user();
        abort_if(! $user, Response::HTTP_UNAUTHORIZED);
        $this->ensureUserCanBattle($user);
        $this->ensureUserIsBattleParticipant($battle, $user);

        if (
            $battle->status === 'ready'
            && (int) $battle->challenger_id !== (int) $user->id
        ) {
            abort(Response::HTTP_FORBIDDEN, 'Only the host can start the duel.');
        }

        if ($battle->status === 'ongoing') {
            $battle->load(['user', 'challenger', 'winnerUser', 'loserUser']);

            return new BattleResource($battle);
        }

        if ($battle->status !== 'ready') {
            throw ValidationException::withMessages([
                'status' => ['Only accepted duels can be started.'],
            ]);
        }

        $battle->status = 'ongoing';
        $battle->started_at = now();
        $battle->result_conflict_count = 0;
        $battle->save();
        $this->refreshDuelRealtimeStateForBattle($battle);
        $battle->load(['user', 'challenger', 'winnerUser', 'loserUser']);

        return new BattleResource($battle);
    }

    public function decline(Request $request, Battle $battle): BattleResource
    {
        $user = $request->user();
        abort_if(! $user, Response::HTTP_UNAUTHORIZED);
        $this->ensureUserCanBattle($user);

        abort_if((int) $battle->user_id !== (int) $user->id, Response::HTTP_FORBIDDEN, 'Only the challenged user can decline.');

        if ($battle->status !== 'pending') {
            throw ValidationException::withMessages([
                'status' => ['Only pending battles can be declined.'],
            ]);
        }

        $battle->status = 'declined';
        $battle->save();
        $this->refreshDuelRealtimeStateForBattle($battle);
        $battle->load(['user', 'challenger', 'winnerUser', 'loserUser']);

        return new BattleResource($battle);
    }

    public function result(SubmitBattleResultRequest $request, Battle $battle): BattleResource
    {
        $user = $request->user();
        abort_if(! $user, Response::HTTP_UNAUTHORIZED);
        $this->ensureUserCanBattle($user);

        $this->ensureUserIsBattleParticipant($battle, $user);

        if ($battle->status === 'game_over') {
            $battle->load(['user', 'challenger', 'winnerUser', 'loserUser']);

            return new BattleResource($battle);
        }

        if ($battle->status !== 'finalizing') {
            throw ValidationException::withMessages([
                'status' => ['Only ended duels in finalizing state can receive results.'],
            ]);
        }

        [$expectedWinnerId, $expectedLoserId] = $this->resolveExpectedResultIds($battle, $user->id, (string) $request->validated('result'));

        $existingWinner = $battle->winner_user_id ? (int) $battle->winner_user_id : null;
        $existingLoser = $battle->loser_user_id ? (int) $battle->loser_user_id : null;

        if ($existingWinner !== null || $existingLoser !== null) {
            if ($existingWinner !== $expectedWinnerId || $existingLoser !== $expectedLoserId) {
                $battle->winner_user_id = null;
                $battle->loser_user_id = null;
                $battle->winner_validated = false;
                $battle->challenger_validated = false;
                $battle->result_conflict_count = (int) $battle->result_conflict_count + 1;
                $attemptsLeft = max(0, self::RESULT_CONFLICT_THRESHOLD - (int) $battle->result_conflict_count);

                if ($attemptsLeft === 0) {
                    $battle->status = 'invalid';
                    $battle->ended_at = now();
                    $battle->save();
                    $this->refreshDuelRealtimeStateForBattle($battle);

                    throw ValidationException::withMessages([
                        'result' => ['This duel has been voided.'],
                        'attempts_left' => ['0'],
                        'result_conflict_count' => [(string) $battle->result_conflict_count],
                        'can_report_opponent' => ['0'],
                    ]);
                }

                $battle->status = 'finalizing';
                $battle->save();
                $this->refreshDuelRealtimeStateForBattle($battle);

                throw ValidationException::withMessages([
                    'result' => [sprintf(
                        'You both chose %s. Attempts left: %d.',
                        strtoupper((string) $request->validated('result')),
                        $attemptsLeft
                    )],
                    'attempts_left' => [(string) $attemptsLeft],
                    'result_conflict_count' => [(string) $battle->result_conflict_count],
                    'can_report_opponent' => ['0'],
                ]);
            }
        } else {
            $battle->winner_user_id = $expectedWinnerId;
            $battle->loser_user_id = $expectedLoserId;
        }

        $actorValidatedColumn = $this->participantValidationColumn($battle, (int) $user->id);
        $battle->{$actorValidatedColumn} = true;
        $battle->status = 'finalizing';
        $battle->save();
        $this->refreshDuelRealtimeStateForBattle($battle);

        $battle = $this->finalizer->finalize($battle);
        $this->refreshDuelRealtimeStateForBattle($battle);
        $battle->load(['user', 'challenger', 'winnerUser', 'loserUser']);

        return new BattleResource($battle);
    }

    public function cancel(Request $request, Battle $battle): BattleResource
    {
        $user = $request->user();
        abort_if(! $user, Response::HTTP_UNAUTHORIZED);
        $this->ensureUserCanBattle($user);
        $this->ensureUserIsBattleParticipant($battle, $user);
        $isHost = (int) $battle->challenger_id === (int) $user->id;
        $forceEnd = filter_var($request->input('force_end', false), FILTER_VALIDATE_BOOLEAN);
        $voidOnClose = filter_var($request->input('void_on_close', false), FILTER_VALIDATE_BOOLEAN);

        if ($battle->status === 'cancelled') {
            $battle->load(['user', 'challenger', 'winnerUser', 'loserUser']);

            return new BattleResource($battle);
        }

        if ($battle->status === 'pending') {
            abort_if(
                ! $isHost,
                Response::HTTP_FORBIDDEN,
                'Only the host can cancel a pending duel invite.'
            );

            $battle->status = 'cancelled';
            $battle->winner_user_id = null;
            $battle->loser_user_id = null;
            $battle->winner_validated = false;
            $battle->challenger_validated = false;
            $battle->result_conflict_count = 0;
            $battle->started_at = null;
            $battle->ended_at = now();
            $battle->save();
            $this->refreshDuelRealtimeStateForBattle($battle);
            $battle->load(['user', 'challenger', 'winnerUser', 'loserUser']);

            return new BattleResource($battle);
        }

        if ($battle->status === 'ready') {
            $battle->status = 'cancelled';
            $battle->winner_user_id = null;
            $battle->loser_user_id = null;
            $battle->winner_validated = false;
            $battle->challenger_validated = false;
            $battle->result_conflict_count = 0;
            $battle->started_at = null;
            $battle->ended_at = now();
            $battle->save();
            $this->refreshDuelRealtimeStateForBattle($battle);
            $battle->load(['user', 'challenger', 'winnerUser', 'loserUser']);

            return new BattleResource($battle);
        }

        if ($battle->status === 'finalizing') {
            $hasLoggedResult = $battle->winner_user_id
                || $battle->loser_user_id
                || $battle->winner_validated
                || $battle->challenger_validated;

            if ($hasLoggedResult) {
                throw ValidationException::withMessages([
                    'status' => ['This duel already has logged results. Complete result confirmation instead.'],
                ]);
            }

            $battle->status = 'invalid';
            $battle->winner_user_id = null;
            $battle->loser_user_id = null;
            $battle->winner_validated = false;
            $battle->challenger_validated = false;
            $battle->result_conflict_count = 0;
            $battle->ended_at = now();
            $battle->save();
            $this->refreshDuelRealtimeStateForBattle($battle);
            $battle->load(['user', 'challenger', 'winnerUser', 'loserUser']);

            return new BattleResource($battle);
        }

        if ($battle->status !== 'ongoing') {
            throw ValidationException::withMessages([
                'status' => ['Only pending, ready, or ongoing duels can be cancelled.'],
            ]);
        }

        if ($voidOnClose) {
            $battle->status = 'invalid';
            $battle->winner_user_id = null;
            $battle->loser_user_id = null;
            $battle->winner_validated = false;
            $battle->challenger_validated = false;
            $battle->result_conflict_count = 0;
            $battle->ended_at = now();
            $battle->save();
            $this->refreshDuelRealtimeStateForBattle($battle);
            $battle->load(['user', 'challenger', 'winnerUser', 'loserUser']);

            return new BattleResource($battle);
        }

        if ($forceEnd) {
            abort_if(
                ! $isHost,
                Response::HTTP_FORBIDDEN,
                'Only the host can end the battle.'
            );
        } else {
            $this->ensureBattleIsInCancelWindow($battle);
        }

        $battle->status = 'cancelled';
        $battle->winner_user_id = null;
        $battle->loser_user_id = null;
        $battle->winner_validated = false;
        $battle->challenger_validated = false;
        $battle->result_conflict_count = 0;
        $battle->ended_at = now();
        $battle->save();
        $this->refreshDuelRealtimeStateForBattle($battle);
        $battle->load(['user', 'challenger', 'winnerUser', 'loserUser']);

        return new BattleResource($battle);
    }

    public function end(Request $request, Battle $battle): BattleResource
    {
        $user = $request->user();
        abort_if(! $user, Response::HTTP_UNAUTHORIZED);
        $this->ensureUserCanBattle($user);
        $this->ensureUserIsBattleParticipant($battle, $user);
        $isHost = (int) $battle->challenger_id === (int) $user->id;

        if (
            $battle->status === 'finalizing'
            && ! $battle->winner_user_id
            && ! $battle->loser_user_id
        ) {
            $battle->load(['user', 'challenger', 'winnerUser', 'loserUser']);

            return new BattleResource($battle);
        }

        if ($battle->status !== 'ongoing') {
            throw ValidationException::withMessages([
                'status' => ['Only ongoing duels can be ended.'],
            ]);
        }

        abort_if(! $isHost, Response::HTTP_FORBIDDEN, 'Only the host can end the battle.');

        $this->ensureBattleIsBeyondCancelWindow($battle);

        $battle->status = 'finalizing';
        $battle->winner_user_id = null;
        $battle->loser_user_id = null;
        $battle->winner_validated = false;
        $battle->challenger_validated = false;
        $battle->result_conflict_count = 0;
        $battle->save();
        $this->refreshDuelRealtimeStateForBattle($battle);
        $battle->load(['user', 'challenger', 'winnerUser', 'loserUser']);

        return new BattleResource($battle);
    }

    public function report(ReportBattleIncidentRequest $request, Battle $battle): BattleResource
    {
        $user = $request->user();
        abort_if(! $user, Response::HTTP_UNAUTHORIZED);
        $this->ensureUserCanBattle($user);
        $this->ensureUserIsBattleParticipant($battle, $user);

        if ($battle->status === 'reported') {
            $battle->load(['user', 'challenger', 'winnerUser', 'loserUser']);

            return new BattleResource($battle);
        }

        $isReportableStatus = $battle->status === 'finalizing'
            || (
                $battle->status === 'invalid'
                && (int) $battle->result_conflict_count >= self::RESULT_CONFLICT_THRESHOLD
            );

        if (! $isReportableStatus) {
            throw ValidationException::withMessages([
                'status' => ['Only ended duels in finalizing/voided state can be reported.'],
            ]);
        }

        if ((int) $battle->result_conflict_count < self::RESULT_CONFLICT_THRESHOLD) {
            throw ValidationException::withMessages([
                'status' => [
                    sprintf(
                        'Report becomes available after %d conflicting result attempts.',
                        self::RESULT_CONFLICT_THRESHOLD
                    ),
                ],
            ]);
        }

        $opponentId = (int) $battle->user_id === (int) $user->id
            ? (int) $battle->challenger_id
            : (int) $battle->user_id;

        $incidentReport = IncidentReport::query()->create([
            'reporter_user_id' => (int) $user->id,
            'reported_user_id' => $opponentId,
            'source_type' => 'battle',
            'source_id' => (int) $battle->id,
            'category' => (string) $request->validated('category', 'duel_dispute'),
            'status' => 'open',
            'severity' => 'medium',
            'details' => (string) $request->validated('message'),
        ]);
        IncidentReportSubmitted::dispatch(
            (int) $incidentReport->id,
            (int) $user->id
        );

        $battle->status = 'reported';
        $battle->winner_user_id = null;
        $battle->loser_user_id = null;
        $battle->winner_validated = false;
        $battle->challenger_validated = false;
        $battle->result_conflict_count = 0;
        $battle->ended_at = now();
        $battle->save();
        $this->refreshDuelRealtimeStateForBattle($battle);
        $battle->load(['user', 'challenger', 'winnerUser', 'loserUser']);

        return new BattleResource($battle);
    }

    private function resolveTargetUser(StoreBattleChallengeRequest $request): User
    {
        $payload = $request->validated();

        if (! empty($payload['invite_token'])) {
            $target = $this->inviteTokens->resolve((string) $payload['invite_token']);
            if (! $target) {
                throw ValidationException::withMessages([
                    'invite_token' => ['Invalid or expired invite token.'],
                ]);
            }

            return $target;
        }

        $username = (string) ($payload['username'] ?? '');
        $target = User::query()->where('username', $username)->first();

        if (! $target) {
            throw ValidationException::withMessages([
                'username' => ['User not found for provided username.'],
            ]);
        }

        return $target;
    }

    private function resolveDuelMode(StoreBattleChallengeRequest $request): string
    {
        $duelMode = trim((string) $request->validated('duel_mode', ''));
        if ($duelMode !== '') {
            return $duelMode;
        }

        return 'beyblade_1v1';
    }

    private function ensureUserCanBattle(User $user): void
    {
        if ($user->hasAnyRole(['admin', 'moderator'])) {
            abort(Response::HTTP_FORBIDDEN, 'This role cannot initiate or participate in player battles.');
        }
    }

    private function ensureUserIsBattleParticipant(Battle $battle, User $user): void
    {
        abort_if(
            (int) $battle->user_id !== (int) $user->id && (int) $battle->challenger_id !== (int) $user->id,
            Response::HTTP_FORBIDDEN,
            'Only duel participants can submit results.'
        );
    }

    /**
     * @return array{int, int}
     */
    private function resolveExpectedResultIds(Battle $battle, int $actorId, string $result): array
    {
        $opponentId = (int) $battle->user_id === $actorId
            ? (int) $battle->challenger_id
            : (int) $battle->user_id;

        if ($result === 'win') {
            return [$actorId, $opponentId];
        }

        return [$opponentId, $actorId];
    }

    private function participantValidationColumn(Battle $battle, int $actorId): string
    {
        if ((int) $battle->user_id === $actorId) {
            return 'winner_validated';
        }

        return 'challenger_validated';
    }

    private function generateUniqueBattleCode(): string
    {
        do {
            $code = strtoupper(Str::random(8));
        } while (Battle::query()->where('battle_code', $code)->exists());

        return $code;
    }

    /**
     * @param array<int, int> $userIds
     */
    private function expireStalePendingBattlesForUsers(array $userIds): void
    {
        $expirySeconds = $this->pendingChallengeExpirySeconds();
        if ($expirySeconds <= 0) {
            return;
        }

        $uniqueUserIds = array_values(array_unique(array_filter($userIds, fn ($userId) => (int) $userId > 0)));
        if ($uniqueUserIds === []) {
            return;
        }

        $cutoff = now()->subSeconds($expirySeconds);
        $staleBattles = Battle::query()
            ->select(['id', 'user_id', 'challenger_id'])
            ->where('status', 'pending')
            ->where('created_at', '<', $cutoff)
            ->where(function ($query) use ($uniqueUserIds): void {
                $query->whereIn('user_id', $uniqueUserIds)
                    ->orWhereIn('challenger_id', $uniqueUserIds);
            })
            ->get();

        if ($staleBattles->isEmpty()) {
            return;
        }

        $staleIds = $staleBattles->pluck('id')->map(fn ($id) => (int) $id)->all();
        $affectedUserIds = $staleBattles->flatMap(function (Battle $battle): array {
            return [(int) $battle->user_id, (int) $battle->challenger_id];
        })->unique()->values()->all();

        Battle::query()
            ->whereIn('id', $staleIds)
            ->update([
                'status' => 'invalid',
                'ended_at' => now(),
                'updated_at' => now(),
            ]);

        $this->refreshDuelRealtimeStateForUsers($affectedUserIds);
    }

    private function pendingChallengeExpirySeconds(): int
    {
        return max(0, (int) config('duel.pending_challenge_ttl_seconds', self::PENDING_CHALLENGE_TTL_SECONDS));
    }

    /**
     * @param array<int, int> $userIds
     */
    private function expireStaleReadyBattlesForUsers(array $userIds): void
    {
        $expirySeconds = $this->readyDuelExpirySeconds();
        if ($expirySeconds <= 0) {
            return;
        }

        $uniqueUserIds = array_values(array_unique(array_filter($userIds, fn ($userId) => (int) $userId > 0)));
        if ($uniqueUserIds === []) {
            return;
        }

        $cutoff = now()->subSeconds($expirySeconds);
        $staleBattles = Battle::query()
            ->select(['id', 'user_id', 'challenger_id'])
            ->where('status', 'ready')
            ->where('updated_at', '<', $cutoff)
            ->where(function ($query) use ($uniqueUserIds): void {
                $query->whereIn('user_id', $uniqueUserIds)
                    ->orWhereIn('challenger_id', $uniqueUserIds);
            })
            ->get();

        if ($staleBattles->isEmpty()) {
            return;
        }

        $staleIds = $staleBattles->pluck('id')->map(fn ($id) => (int) $id)->all();
        $affectedUserIds = $staleBattles->flatMap(function (Battle $battle): array {
            return [(int) $battle->user_id, (int) $battle->challenger_id];
        })->unique()->values()->all();

        Battle::query()
            ->whereIn('id', $staleIds)
            ->update([
                'status' => 'invalid',
                'winner_user_id' => null,
                'loser_user_id' => null,
                'winner_validated' => false,
                'challenger_validated' => false,
                'result_conflict_count' => 0,
                'ended_at' => now(),
                'updated_at' => now(),
            ]);

        $this->refreshDuelRealtimeStateForUsers($affectedUserIds);
    }

    private function readyDuelExpirySeconds(): int
    {
        return max(0, (int) config('duel.ready_duel_ttl_seconds', self::READY_DUEL_TTL_SECONDS));
    }

    /**
     * @param array<int, int> $userIds
     */
    private function runDuelExpiryMaintenanceForUsers(array $userIds): void
    {
        $uniqueUserIds = array_values(array_unique(array_filter($userIds, fn ($userId) => (int) $userId > 0)));
        if ($uniqueUserIds === []) {
            return;
        }

        $usersToRefresh = [];

        foreach ($uniqueUserIds as $userId) {
            $key = "duel:expiry:maintenance:user:{$userId}";
            $shouldRun = true;

            try {
                $shouldRun = Cache::add(
                    $key,
                    now()->toIso8601String(),
                    now()->addSeconds(self::DUEL_EXPIRY_MAINTENANCE_INTERVAL_SECONDS)
                );
            } catch (Throwable) {
                $shouldRun = true;
            }

            if ($shouldRun) {
                $usersToRefresh[] = (int) $userId;
            }
        }

        if ($usersToRefresh === []) {
            return;
        }

        $this->expireStalePendingBattlesForUsers($usersToRefresh);
        $this->expireStaleReadyBattlesForUsers($usersToRefresh);
        $this->expireStaleUnresolvedFinalizingBattlesForUsers($usersToRefresh);
    }

    /**
     * @param array<int, int> $userIds
     */
    private function expireStaleUnresolvedFinalizingBattlesForUsers(array $userIds): void
    {
        $expirySeconds = $this->unresolvedFinalizingExpirySeconds();
        if ($expirySeconds <= 0) {
            return;
        }

        $uniqueUserIds = array_values(array_unique(array_filter($userIds, fn ($userId) => (int) $userId > 0)));
        if ($uniqueUserIds === []) {
            return;
        }

        $cutoff = now()->subSeconds($expirySeconds);
        $staleBattles = Battle::query()
            ->select(['id', 'user_id', 'challenger_id'])
            ->where('status', 'finalizing')
            ->whereNull('winner_user_id')
            ->whereNull('loser_user_id')
            ->where('winner_validated', false)
            ->where('challenger_validated', false)
            ->where(function ($query): void {
                $query->whereNull('result_conflict_count')
                    ->orWhere('result_conflict_count', 0);
            })
            ->where('updated_at', '<', $cutoff)
            ->where(function ($query) use ($uniqueUserIds): void {
                $query->whereIn('user_id', $uniqueUserIds)
                    ->orWhereIn('challenger_id', $uniqueUserIds);
            })
            ->get();

        if ($staleBattles->isEmpty()) {
            return;
        }

        $staleIds = $staleBattles->pluck('id')->map(fn ($id) => (int) $id)->all();
        $affectedUserIds = $staleBattles->flatMap(function (Battle $battle): array {
            return [(int) $battle->user_id, (int) $battle->challenger_id];
        })->unique()->values()->all();

        Battle::query()
            ->whereIn('id', $staleIds)
            ->update([
                'status' => 'invalid',
                'ended_at' => now(),
                'updated_at' => now(),
            ]);

        $this->refreshDuelRealtimeStateForUsers($affectedUserIds);
    }

    private function unresolvedFinalizingExpirySeconds(): int
    {
        return max(
            0,
            (int) config('duel.unresolved_finalizing_ttl_seconds', self::UNRESOLVED_FINALIZING_TTL_SECONDS)
        );
    }

    private function ensureBattleIsInCancelWindow(Battle $battle): void
    {
        $this->ensureBattleHasStarted($battle);

        $cancelDeadline = $battle->started_at->copy()->addSeconds(self::CANCEL_GRACE_SECONDS);
        if (now()->greaterThan($cancelDeadline)) {
            throw ValidationException::withMessages([
                'status' => ['Cancel window expired. Use end/report flow instead.'],
            ]);
        }
    }

    private function ensureBattleIsBeyondCancelWindow(Battle $battle): void
    {
        $this->ensureBattleHasStarted($battle);

        $cancelDeadline = $battle->started_at->copy()->addSeconds(self::CANCEL_GRACE_SECONDS);
        if (now()->lessThan($cancelDeadline)) {
            throw ValidationException::withMessages([
                'status' => ['Results/end are available only after the 2-minute-and-30-second grace period.'],
            ]);
        }
    }

    private function ensureBattleHasStarted(Battle $battle): void
    {
        if (! $battle->started_at) {
            throw ValidationException::withMessages([
                'status' => ['Battle has not started yet.'],
            ]);
        }
    }

    /**
     * @return array<string, mixed>|null
     */
    private function resolveCurrentBattlePayload(User $user): ?array
    {
        $cacheKey = $this->duelCurrentCacheKey((int) $user->id);

        try {
            /** @var array<string, mixed>|null */
            return Cache::remember(
                $cacheKey,
                now()->addSeconds(self::DUEL_CURRENT_CACHE_TTL_SECONDS),
                function () use ($user): ?array {
                    return $this->queryCurrentBattlePayload($user);
                }
            );
        } catch (Throwable) {
            // Fail open: duel endpoints should still work even if cache backend is unavailable.
            return $this->queryCurrentBattlePayload($user);
        }
    }

    private function refreshDuelRealtimeStateForBattle(Battle $battle): void
    {
        $this->refreshDuelRealtimeStateForUsers([
            (int) $battle->user_id,
            (int) $battle->challenger_id,
        ]);
    }

    /**
     * @param array<int, int> $userIds
     */
    private function refreshDuelRealtimeStateForUsers(array $userIds): void
    {
        $uniqueUserIds = array_values(array_unique(array_filter($userIds, fn ($userId) => (int) $userId > 0)));

        foreach ($uniqueUserIds as $userId) {
            try {
                Cache::forget($this->duelCurrentCacheKey((int) $userId));
                $versionKey = $this->duelStreamVersionKey((int) $userId);
                $nextVersion = ((int) Cache::get($versionKey, 0)) + 1;
                Cache::put($versionKey, $nextVersion, now()->addSeconds(self::DUEL_STREAM_VERSION_TTL_SECONDS));
            } catch (Throwable) {
                // Ignore cache invalidation failures when cache backend is down.
            }

            $this->broadcastDuelRealtimeStateForUser((int) $userId);
        }
    }

    private function broadcastDuelRealtimeStateForUser(int $userId): void
    {
        try {
            $user = User::query()->find($userId);
            if (! $user) {
                return;
            }

            $payload = $this->resolveCurrentBattlePayload($user);
            event(new DuelStateUpdated($userId, $payload));
        } catch (Throwable) {
            // Do not fail duel actions if websocket broadcast fails.
        }
    }

    private function readDuelStreamVersion(int $userId): int
    {
        try {
            return (int) Cache::get($this->duelStreamVersionKey($userId), 0);
        } catch (Throwable) {
            return 0;
        }
    }

    private function duelCurrentCacheKey(int $userId): string
    {
        return "duel:current:user:{$userId}";
    }

    private function duelStreamVersionKey(int $userId): string
    {
        return "duel:stream:version:user:{$userId}";
    }

    /**
     * @return array<string, mixed>
     */
    private function buildDuelStreamPayload(User $user): array
    {
        $battlePayload = $this->resolveCurrentBattlePayload($user);

        return [
            'duel_id' => $battlePayload['id'] ?? null,
            'status' => $battlePayload['status'] ?? null,
            'server_time' => now()->toIso8601String(),
            'data' => $battlePayload,
        ];
    }

    /**
     * @param array<string, mixed> $payload
     */
    private function emitDuelSseEvent(string $event, int $id, array $payload): void
    {
        echo "id: {$id}\n";
        echo "event: {$event}\n";
        echo 'data: '.json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)."\n\n";

        $this->flushSseBuffer();
    }

    private function flushSseBuffer(): void
    {
        while (ob_get_level() > 0) {
            ob_end_flush();
        }

        flush();
    }

    private function duelStreamDurationSeconds(): int
    {
        if (app()->environment('testing')) {
            return 1;
        }

        return self::DUEL_STREAM_DURATION_SECONDS;
    }

    /**
     * @return array<string, mixed>|null
     */
    private function queryCurrentBattlePayload(User $user): ?array
    {
        $recentTerminalCutoff = now()->subMinutes(2);

        $battle = Battle::query()
            ->select('battles.*')
            ->selectSub(function ($sub) use ($user): void {
                $sub->from('ranking_history as rh')
                    ->join('ranking_boards as rb', 'rb.id', '=', 'rh.leaderboard_id')
                    ->join('ranking_types as rt', 'rt.id', '=', 'rb.ruleset_id')
                    ->select('rh.points_delta')
                    ->whereColumn('rh.source_id', 'battles.id')
                    ->where('rh.source_type', 'battle')
                    ->where('rh.user_id', (int) $user->id)
                    ->where('rb.scope_level', 'global')
                    ->where('rt.code', 'duel_ranking')
                    ->limit(1);
            }, 'actor_points_delta')
            ->where(function ($query) use ($recentTerminalCutoff): void {
                $query->whereIn('status', ['pending', 'ready', 'ongoing', 'finalizing'])
                    ->orWhere(function ($terminalQuery) use ($recentTerminalCutoff): void {
                        $terminalQuery
                            ->whereIn('status', ['game_over', 'invalid'])
                            ->where('updated_at', '>=', $recentTerminalCutoff);
                    });
            })
            ->where(function ($query) use ($user): void {
                $query->where('user_id', $user->id)
                    ->orWhere('challenger_id', $user->id);
            })
            ->latest('id')
            ->first();

        if (! $battle) {
            return null;
        }

        $battle->load(['user', 'challenger', 'winnerUser', 'loserUser']);

        return (new BattleResource($battle))->resolve();
    }

    private function isSingleWorkerCliServer(): bool
    {
        if (PHP_SAPI !== 'cli-server') {
            return false;
        }

        $workerCount = (int) (getenv('PHP_CLI_SERVER_WORKERS') ?: 1);

        return $workerCount < 2;
    }
}
