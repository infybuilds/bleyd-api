<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Resources\Api\V1\RankingScoreResource;
use App\Models\RankingScore;
use App\Services\Ranking\AdminRankingScoreService;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

class AdminRankingScoreController extends Controller
{
    public function __construct(private readonly AdminRankingScoreService $service) {}

    public function update(Request $request, RankingScore $score): RankingScoreResource
    {
        $validated = $request->validate([
            'points' => ['required', 'numeric', 'min:0'],
        ]);

        $updated = $this->service->updatePoints($score, (float) $validated['points']);

        return new RankingScoreResource($updated);
    }

    public function destroy(RankingScore $score): Response
    {
        $this->service->deleteScore($score);

        return response()->noContent();
    }
}
