<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\Tournament;
use App\Services\Tournament\TournamentStandingsService;
use Illuminate\Http\JsonResponse;

class TournamentStandingsController extends Controller
{
    public function __construct(private readonly TournamentStandingsService $standings)
    {
    }

    public function show(Tournament $tournament): JsonResponse
    {
        $payload = $this->standings->build($tournament);

        return response()->json([
            'data' => [
                'tournament_id' => $tournament->id,
                'mode' => $payload['mode'] ?? null,
                'columns' => $payload['columns'] ?? [],
                'scoring' => $payload['scoring'] ?? [],
                'ranking_mode' => $payload['ranking_mode'] ?? null,
                'standings' => $payload['standings'] ?? [],
            ],
        ]);
    }
}
