<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Resources\Api\V1\TournamentRoundResource;
use App\Models\Tournament;
use App\Models\TournamentRound;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Http\Response;

class TournamentRoundController extends Controller
{
    public function index(Request $request, Tournament $tournament): AnonymousResourceCollection
    {
        $query = TournamentRound::query()
            ->where('tournament_id', $tournament->id)
            ->withCount('matches');

        if ($bracketType = $request->string('bracket_type')->toString()) {
            $query->where('bracket_type', $bracketType);
        }

        if ($groupNumber = $request->integer('group_number')) {
            $query->where('group_number', $groupNumber);
        }

        $perPage = max(1, min((int) $request->integer('per_page', 20), 100));

        $rounds = $query
            ->orderBy('round_number')
            ->orderBy('id')
            ->paginate($perPage)
            ->appends($request->query());

        return TournamentRoundResource::collection($rounds);
    }

    public function show(Tournament $tournament, TournamentRound $round): TournamentRoundResource
    {
        $round = $this->resolveRound($tournament, $round);
        $round->loadCount('matches');

        return new TournamentRoundResource($round);
    }

    private function resolveRound(Tournament $tournament, TournamentRound $round): TournamentRound
    {
        abort_if((int) $round->tournament_id !== (int) $tournament->id, Response::HTTP_NOT_FOUND);

        return $round;
    }
}
