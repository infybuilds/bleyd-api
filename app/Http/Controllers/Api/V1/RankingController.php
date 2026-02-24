<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\IndexRankingBoardHistoryRequest;
use App\Http\Requests\Api\V1\IndexRankingBoardsRequest;
use App\Http\Requests\Api\V1\IndexRankingBoardScoresRequest;
use App\Http\Requests\Api\V1\IndexRankingTypesRequest;
use App\Http\Resources\Api\V1\RankingBoardResource;
use App\Http\Resources\Api\V1\RankingHistoryResource;
use App\Http\Resources\Api\V1\RankingScoreResource;
use App\Http\Resources\Api\V1\RankingTypeResource;
use App\Models\RankingBoard;
use App\Models\RankingHistory;
use App\Models\RankingScore;
use App\Models\RankingType;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;

class RankingController extends Controller
{
    public function types(IndexRankingTypesRequest $request): AnonymousResourceCollection
    {
        $query = RankingType::query();
        $filters = $request->validated();

        if (array_key_exists('source_domain', $filters)) {
            $query->where('source_domain', $filters['source_domain']);
        }

        if (array_key_exists('is_active', $filters)) {
            $query->where('is_active', (bool) $filters['is_active']);
        }

        $perPage = max(1, min((int) ($filters['per_page'] ?? 20), 100));

        $types = $query
            ->orderBy('id')
            ->cursorPaginate($perPage)
            ->appends($request->query());

        return RankingTypeResource::collection($types);
    }

    public function boards(IndexRankingBoardsRequest $request): AnonymousResourceCollection
    {
        $query = RankingBoard::query()
            ->with(['ruleset', 'region', 'province', 'city', 'barangay']);

        $filters = $request->validated();

        foreach ([
            'ruleset_id',
            'scope_level',
            'region_id',
            'province_id',
            'city_id',
            'barangay_id',
            'season_key',
        ] as $field) {
            if (array_key_exists($field, $filters)) {
                $query->where($field, $filters[$field]);
            }
        }

        if (array_key_exists('is_active', $filters)) {
            $query->where('is_active', (bool) $filters['is_active']);
        }

        $perPage = max(1, min((int) ($filters['per_page'] ?? 20), 100));

        $boards = $query
            ->orderBy('id')
            ->cursorPaginate($perPage)
            ->appends($request->query());

        return RankingBoardResource::collection($boards);
    }

    public function showBoard(RankingBoard $board): RankingBoardResource
    {
        $board->load(['ruleset', 'region', 'province', 'city', 'barangay']);

        return new RankingBoardResource($board);
    }

    public function scores(
        IndexRankingBoardScoresRequest $request,
        RankingBoard $board
    ): AnonymousResourceCollection {
        $filters = $request->validated();

        $sortBy = $filters['sort_by'] ?? 'rank_position';
        $sortDir = $filters['sort_dir'] ?? ($sortBy === 'points' ? 'desc' : 'asc');

        $scores = RankingScore::query()
            ->where('leaderboard_id', $board->id)
            ->with('user')
            ->orderBy($sortBy, $sortDir)
            ->orderBy('id', $sortDir)
            ->cursorPaginate(max(1, min((int) ($filters['per_page'] ?? 20), 100)))
            ->appends($request->query());

        return RankingScoreResource::collection($scores);
    }

    public function history(
        IndexRankingBoardHistoryRequest $request,
        RankingBoard $board
    ): AnonymousResourceCollection {
        $filters = $request->validated();

        $query = RankingHistory::query()
            ->where('leaderboard_id', $board->id)
            ->with('user');

        if (array_key_exists('source_type', $filters)) {
            $query->where('source_type', $filters['source_type']);
        }

        if (array_key_exists('user_id', $filters)) {
            $query->where('user_id', $filters['user_id']);
        }

        if (array_key_exists('from', $filters)) {
            $query->where('occurred_at', '>=', $filters['from']);
        }

        if (array_key_exists('to', $filters)) {
            $query->where('occurred_at', '<=', $filters['to']);
        }

        $history = $query
            ->orderBy('occurred_at', 'desc')
            ->orderBy('id', 'desc')
            ->cursorPaginate(max(1, min((int) ($filters['per_page'] ?? 20), 100)))
            ->appends($request->query());

        return RankingHistoryResource::collection($history);
    }
}
