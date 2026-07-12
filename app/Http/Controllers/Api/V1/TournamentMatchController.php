<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Concerns\AuthorizesTournamentManagement;
use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\ReportTournamentMatchResultRequest;
use App\Http\Requests\Api\V1\UpdateTournamentMatchRequest;
use App\Http\Resources\Api\V1\TournamentMatchResource;
use App\Models\Tournament;
use App\Models\TournamentMatch;
use App\Services\Tournament\ReportTournamentMatchResultService;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Http\Response;
use Illuminate\Validation\ValidationException;

class TournamentMatchController extends Controller
{
    use AuthorizesTournamentManagement;

    public function __construct(private readonly ReportTournamentMatchResultService $reportService) {}

    public function index(Request $request, Tournament $tournament): AnonymousResourceCollection
    {
        $query = TournamentMatch::query()
            ->where('tournament_id', $tournament->id)
            ->with([
                'round',
                'station',
                'participant1.playerProfile',
                'participant2.playerProfile',
                'winnerPlayer.playerProfile',
                'nextMatch',
                'loserNextMatch',
            ]);

        if ($status = $request->string('status')->toString()) {
            $query->where('status', $status);
        }

        if ($roundId = $request->integer('round_id')) {
            $query->where('round_id', $roundId);
        }

        if ($stationId = $request->integer('station_id')) {
            $query->where('station_id', $stationId);
        }

        $perPage = max(1, min((int) $request->integer('per_page', 20), 100));

        $matches = $query
            ->orderBy('round_id')
            ->orderBy('match_number')
            ->orderBy('id')
            ->paginate($perPage)
            ->appends($request->query());

        return TournamentMatchResource::collection($matches);
    }

    public function show(Tournament $tournament, TournamentMatch $match): TournamentMatchResource
    {
        $match = $this->resolveMatch($tournament, $match);
        $match->load([
            'round',
            'station',
            'participant1.playerProfile',
            'participant2.playerProfile',
            'winnerPlayer.playerProfile',
            'nextMatch',
            'loserNextMatch',
        ]);

        return new TournamentMatchResource($match);
    }

    public function update(
        UpdateTournamentMatchRequest $request,
        Tournament $tournament,
        TournamentMatch $match
    ): TournamentMatchResource {
        $this->authorizeTournamentManagement($request, $tournament, 'tournament.match_update', [
            'match_id' => (int) $match->id,
        ]);

        $match = $this->resolveMatch($tournament, $match);

        if ($match->status === 'completed') {
            throw ValidationException::withMessages([
                'status' => ['Completed matches cannot be modified.'],
            ]);
        }

        $payload = $request->validated();

        if (isset($payload['participant1_id'], $payload['participant2_id'])
            && (int) $payload['participant1_id'] === (int) $payload['participant2_id']) {
            throw ValidationException::withMessages([
                'participant2_id' => ['participant2_id must be different from participant1_id.'],
            ]);
        }

        if (isset($payload['station_id']) && $payload['station_id'] !== null) {
            $occupied = TournamentMatch::query()
                ->where('station_id', (int) $payload['station_id'])
                ->whereIn('status', ['pending', 'ongoing'])
                ->where('id', '!=', $match->id)
                ->exists();

            if ($occupied) {
                throw ValidationException::withMessages([
                    'station_id' => ['Station already has an active match assigned.'],
                ]);
            }
        }

        if (isset($payload['status'])) {
            $this->assertMatchStatusTransitionAllowed($match->status, (string) $payload['status']);
        }

        foreach (['participant1_id', 'participant2_id'] as $playerField) {
            if (isset($payload[$playerField]) && $payload[$playerField] !== null) {
                $exists = $tournament->players()->where('id', (int) $payload[$playerField])->exists();
                if (! $exists) {
                    throw ValidationException::withMessages([
                        $playerField => ["{$playerField} must belong to the tournament."],
                    ]);
                }
            }
        }

        $match->fill($payload);
        $match->save();
        $match->load([
            'round',
            'station',
            'participant1.playerProfile',
            'participant2.playerProfile',
            'winnerPlayer.playerProfile',
            'nextMatch',
            'loserNextMatch',
        ]);

        return new TournamentMatchResource($match);
    }

    public function reportResult(
        ReportTournamentMatchResultRequest $request,
        Tournament $tournament,
        TournamentMatch $match
    ): TournamentMatchResource {
        $this->authorizeTournamentManagement($request, $tournament, 'tournament.match_report_result', [
            'match_id' => (int) $match->id,
        ]);

        $match = $this->resolveMatch($tournament, $match);
        $reported = $this->reportService->handle($tournament, $match, $request->validated());

        return new TournamentMatchResource($reported);
    }

    private function resolveMatch(Tournament $tournament, TournamentMatch $match): TournamentMatch
    {
        abort_if((int) $match->tournament_id !== (int) $tournament->id, Response::HTTP_NOT_FOUND);

        return $match;
    }

    private function assertMatchStatusTransitionAllowed(string $current, string $next): void
    {
        $allowedTransitions = [
            'pending' => ['pending', 'ongoing'],
            'ongoing' => ['ongoing', 'pending'],
            'completed' => [],
        ];

        $allowed = $allowedTransitions[$current] ?? [];

        if (! in_array($next, $allowed, true)) {
            throw ValidationException::withMessages([
                'status' => ["Invalid match status transition from {$current} to {$next}."],
            ]);
        }
    }
}
