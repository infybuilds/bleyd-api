<?php

namespace App\Http\Controllers\Api\V1;

use App\Events\Incident\IncidentReportSubmitted;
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
use Illuminate\Validation\ValidationException;
use Illuminate\Support\Str;

class BattleController extends Controller
{
    private const CANCEL_GRACE_SECONDS = 150;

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

        $battle = Battle::query()
            ->whereIn('status', ['pending', 'ready', 'ongoing', 'finalizing'])
            ->where(function ($query) use ($user): void {
                $query->where('user_id', $user->id)
                    ->orWhere('challenger_id', $user->id);
            })
            ->latest('id')
            ->first();

        if (! $battle) {
            return response()->json(['data' => null]);
        }

        $battle->load(['user', 'challenger', 'winnerUser', 'loserUser']);

        return response()->json(['data' => (new BattleResource($battle))->toArray($request)]);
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
        $battle->save();
        $battle->load(['user', 'challenger', 'winnerUser', 'loserUser']);

        return new BattleResource($battle);
    }

    public function start(Request $request, Battle $battle): BattleResource
    {
        $user = $request->user();
        abort_if(! $user, Response::HTTP_UNAUTHORIZED);
        $this->ensureUserCanBattle($user);
        $this->ensureUserIsBattleParticipant($battle, $user);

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
        $battle->save();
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
                $battle->status = 'ongoing';
                $battle->save();

                throw ValidationException::withMessages([
                    'result' => ['Conflicting result submitted. Duel result was reset. Submit again to finalize.'],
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

        $battle = $this->finalizer->finalize($battle);
        $battle->load(['user', 'challenger', 'winnerUser', 'loserUser']);

        return new BattleResource($battle);
    }

    public function cancel(Request $request, Battle $battle): BattleResource
    {
        $user = $request->user();
        abort_if(! $user, Response::HTTP_UNAUTHORIZED);
        $this->ensureUserCanBattle($user);
        $this->ensureUserIsBattleParticipant($battle, $user);

        if ($battle->status === 'cancelled') {
            $battle->load(['user', 'challenger', 'winnerUser', 'loserUser']);

            return new BattleResource($battle);
        }

        if ($battle->status !== 'ongoing') {
            throw ValidationException::withMessages([
                'status' => ['Only ongoing duels can be cancelled.'],
            ]);
        }

        $this->ensureBattleIsInCancelWindow($battle);

        $battle->status = 'cancelled';
        $battle->winner_user_id = null;
        $battle->loser_user_id = null;
        $battle->winner_validated = false;
        $battle->challenger_validated = false;
        $battle->ended_at = now();
        $battle->save();
        $battle->load(['user', 'challenger', 'winnerUser', 'loserUser']);

        return new BattleResource($battle);
    }

    public function end(Request $request, Battle $battle): BattleResource
    {
        $user = $request->user();
        abort_if(! $user, Response::HTTP_UNAUTHORIZED);
        $this->ensureUserCanBattle($user);
        $this->ensureUserIsBattleParticipant($battle, $user);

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

        $this->ensureBattleIsBeyondCancelWindow($battle);

        $battle->status = 'finalizing';
        $battle->winner_user_id = null;
        $battle->loser_user_id = null;
        $battle->winner_validated = false;
        $battle->challenger_validated = false;
        $battle->save();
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

        if ($battle->status !== 'finalizing') {
            throw ValidationException::withMessages([
                'status' => ['Only ended duels in finalizing state can be reported.'],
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
        $battle->ended_at = now();
        $battle->save();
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
}
