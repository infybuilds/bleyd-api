<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Resources\Api\V1\TournamentMatchResource;
use App\Http\Resources\Api\V1\TournamentRoundResource;
use App\Http\Resources\Api\V1\TournamentResource;
use App\Models\Tournament;
use App\Services\Tournament\GenerateDoubleStageFinalsService;
use App\Services\Tournament\GenerateSwissRoundService;
use App\Services\Tournament\StartTournamentService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

class TournamentBracketGenerationController extends Controller
{
    public function __construct(
        private readonly GenerateSwissRoundService $generateSwissRoundService,
        private readonly GenerateDoubleStageFinalsService $generateDoubleStageFinalsService,
        private readonly StartTournamentService $startTournamentService
    ) {
    }

    public function start(Request $request, Tournament $tournament): JsonResponse
    {
        $this->ensureOrganizer($request, $tournament);

        $generated = $this->startTournamentService->handle($tournament);

        return response()->json([
            'data' => [
                'tournament' => TournamentResource::make($generated['tournament'])->resolve($request),
                'rounds' => TournamentRoundResource::collection($generated['rounds'])->resolve($request),
                'matches' => TournamentMatchResource::collection($generated['matches'])->resolve($request),
                'meta' => $generated['meta'],
            ],
        ], Response::HTTP_CREATED);
    }

    public function generateSwissNextRound(Request $request, Tournament $tournament): JsonResponse
    {
        $this->ensureOrganizer($request, $tournament);

        $generated = $this->generateSwissRoundService->handle($tournament);

        return response()->json([
            'data' => [
                'round' => TournamentRoundResource::make($generated['round'])->resolve($request),
                'matches' => TournamentMatchResource::collection($generated['matches'])->resolve($request),
                'meta' => $generated['meta'],
            ],
        ], Response::HTTP_CREATED);
    }

    public function generateDoubleStageFinals(Request $request, Tournament $tournament): JsonResponse
    {
        $this->ensureOrganizer($request, $tournament);

        $generated = $this->generateDoubleStageFinalsService->handle($tournament);

        return response()->json([
            'data' => [
                'round' => TournamentRoundResource::make($generated['round'])->resolve($request),
                'matches' => TournamentMatchResource::collection($generated['matches'])->resolve($request),
                'meta' => $generated['meta'],
            ],
        ], Response::HTTP_CREATED);
    }

    private function ensureOrganizer(Request $request, Tournament $tournament): void
    {
        $user = $request->user();

        abort_if(! $user, Response::HTTP_UNAUTHORIZED);
        abort_if((int) $user->id !== (int) $tournament->organizer_user_id, Response::HTTP_FORBIDDEN);
    }
}
