<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\IndexRankingBoardScoresRequest;
use App\Http\Resources\Api\V1\AdminRankingScoreResource;
use App\Models\RankingBoard;
use App\Models\RankingScore;
use App\Services\Ranking\AdminRankingScoreService;
use App\Services\Ranking\ListRankingBoardScoresService;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Http\Response;

class AdminRankingScoreController extends Controller
{
    public function __construct(private readonly AdminRankingScoreService $service) {}

    public function index(
        IndexRankingBoardScoresRequest $request,
        RankingBoard $board,
        ListRankingBoardScoresService $service
    ): AnonymousResourceCollection {
        $scores = $service
            ->handle($board, $request->validated())
            ->appends($request->query());

        return AdminRankingScoreResource::collection($scores);
    }

    public function update(Request $request, RankingScore $score): AdminRankingScoreResource
    {
        $validated = $request->validate([
            'points' => ['required', 'numeric', 'min:0'],
        ]);

        $updated = $this->service->updatePoints($score, (float) $validated['points']);

        return new AdminRankingScoreResource($updated);
    }

    public function destroy(RankingScore $score): Response
    {
        $this->service->deleteScore($score);

        return response()->noContent();
    }
}
