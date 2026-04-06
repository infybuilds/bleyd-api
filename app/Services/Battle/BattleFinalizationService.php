<?php

namespace App\Services\Battle;

use App\Models\Battle;
use App\Models\PlayerProfile;
use App\Models\RankingBoard;
use App\Models\RankingHistory;
use App\Models\RankingScore;
use App\Models\RankingType;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class BattleFinalizationService
{
    public function finalizeReportedAdmission(Battle $battle, int $reporterUserId, int $reportedUserId): Battle
    {
        return DB::transaction(function () use ($battle, $reporterUserId, $reportedUserId): Battle {
            /** @var Battle $lockedBattle */
            $lockedBattle = Battle::query()
                ->whereKey($battle->id)
                ->lockForUpdate()
                ->firstOrFail();

            if ($lockedBattle->status === 'game_over') {
                return $lockedBattle;
            }

            [$winnerProfileId, $loserProfileId, $winnerUserId, $loserUserId] = $this->resolveAdmissionOutcome(
                $lockedBattle,
                $reporterUserId,
                $reportedUserId
            );

            $lockedBattle->winner_profile_id = $winnerProfileId;
            $lockedBattle->loser_profile_id = $loserProfileId;
            $lockedBattle->winner_user_id = $winnerUserId;
            $lockedBattle->loser_user_id = $loserUserId;
            $lockedBattle->winner_validated = true;
            $lockedBattle->challenger_validated = true;
            $lockedBattle->result_conflict_count = 0;
            $lockedBattle->status = 'finalizing';
            $lockedBattle->save();

            return $this->finalize($lockedBattle);
        });
    }

    public function finalize(Battle $battle): Battle
    {
        return DB::transaction(function () use ($battle): Battle {
            /** @var Battle $lockedBattle */
            $lockedBattle = Battle::query()
                ->whereKey($battle->id)
                ->lockForUpdate()
                ->firstOrFail();

            if ($lockedBattle->status === 'game_over') {
                return $lockedBattle;
            }

            if (
                $lockedBattle->status !== 'finalizing'
                || ! $lockedBattle->winner_profile_id
                || ! $lockedBattle->loser_profile_id
                || ! $lockedBattle->winner_validated
                || ! $lockedBattle->challenger_validated
            ) {
                return $lockedBattle;
            }

            $winnerId = (int) $lockedBattle->winner_profile_id;
            $loserId = (int) $lockedBattle->loser_profile_id;
            $ruleset = $this->ensureDuelRankingRuleset();
            $winnerStreakBefore = $this->resolveCurrentWinStreak((int) $ruleset->id, $winnerId);
            $winnerDelta = $this->winnerPointsDelta($winnerStreakBefore);
            $loserDelta = -5.0;
            $winnerStreakAfter = $winnerStreakBefore + 1;
            $occurredAt = now();

            $winnerBoards = $this->boardsForProfile((int) $ruleset->id, $winnerId);
            $loserBoards = $this->boardsForProfile((int) $ruleset->id, $loserId);

            $touchedBoardIds = [];

            foreach ($winnerBoards as $board) {
                $this->applyRankingDelta(
                    leaderboardId: (int) $board->id,
                    playerProfileId: $winnerId,
                    pointsDelta: $winnerDelta,
                    isWin: true,
                    battleId: (int) $lockedBattle->id,
                    occurredAt: $occurredAt->toDateTimeString(),
                    note: 'Duel win',
                    nextWinStreak: $winnerStreakAfter
                );
                $touchedBoardIds[(int) $board->id] = true;
            }

            foreach ($loserBoards as $board) {
                $this->applyRankingDelta(
                    leaderboardId: (int) $board->id,
                    playerProfileId: $loserId,
                    pointsDelta: $loserDelta,
                    isWin: false,
                    battleId: (int) $lockedBattle->id,
                    occurredAt: $occurredAt->toDateTimeString(),
                    note: 'Duel loss',
                    nextWinStreak: 0
                );
                $touchedBoardIds[(int) $board->id] = true;
            }

            foreach (array_keys($touchedBoardIds) as $boardId) {
                $this->recalculateBoardRanks((int) $boardId);
            }

            $lockedBattle->status = 'game_over';
            $lockedBattle->ended_at = $occurredAt;
            $lockedBattle->result_conflict_count = 0;
            $lockedBattle->save();

            return $lockedBattle;
        });
    }

    /**
     * @return array{int, int, int, int}
     */
    private function resolveAdmissionOutcome(Battle $battle, int $reporterUserId, int $reportedUserId): array
    {
        if (
            (int) $battle->user_id === $reporterUserId
            && (int) $battle->challenger_id === $reportedUserId
            && $battle->player_profile_id
            && $battle->challenger_profile_id
        ) {
            return [
                (int) $battle->player_profile_id,
                (int) $battle->challenger_profile_id,
                (int) $battle->user_id,
                (int) $battle->challenger_id,
            ];
        }

        if (
            (int) $battle->challenger_id === $reporterUserId
            && (int) $battle->user_id === $reportedUserId
            && $battle->challenger_profile_id
            && $battle->player_profile_id
        ) {
            return [
                (int) $battle->challenger_profile_id,
                (int) $battle->player_profile_id,
                (int) $battle->challenger_id,
                (int) $battle->user_id,
            ];
        }

        throw ValidationException::withMessages([
            'report' => ['Unable to resolve duel concession participants from this report.'],
        ]);
    }

    private function winnerPointsDelta(int $currentStreak): float
    {
        return match (true) {
            $currentStreak <= 0 => 5.0,
            $currentStreak === 1 => 10.0,
            default => 15.0,
        };
    }

    private function resolveCurrentWinStreak(int $rulesetId, int $playerProfileId): int
    {
        $globalBoardId = RankingBoard::query()
            ->where('ruleset_id', $rulesetId)
            ->where('scope_level', 'global')
            ->value('id');

        if (! $globalBoardId) {
            return 0;
        }

        $current = RankingScore::query()
            ->where('leaderboard_id', (int) $globalBoardId)
            ->where('player_profile_id', $playerProfileId)
            ->lockForUpdate()
            ->value('win_streak');

        return max(0, (int) ($current ?? 0));
    }

    private function ensureDuelRankingRuleset(): RankingType
    {
        $ruleset = RankingType::query()->firstOrCreate(
            ['code' => 'duel_ranking'],
            [
                'name' => 'Duel Ranking',
                'source_domain' => 'battle',
                'is_active' => true,
            ]
        );

        RankingBoard::query()->firstOrCreate(
            [
                'ruleset_id' => $ruleset->id,
                'scope_level' => 'global',
                'region_id' => null,
                'province_id' => null,
                'city_id' => null,
                'barangay_id' => null,
                'season_key' => null,
            ],
            [
                'is_active' => true,
                'starts_at' => null,
                'ends_at' => null,
            ]
        );

        return $ruleset;
    }

    /**
     * @return Collection<int, RankingBoard>
     */
    private function boardsForProfile(int $rulesetId, int $playerProfileId): Collection
    {
        /** @var PlayerProfile|null $profile */
        $profile = PlayerProfile::query()->find($playerProfileId);

        /** @var Collection<int, RankingBoard> $boards */
        $boards = RankingBoard::query()
            ->where('ruleset_id', $rulesetId)
            ->where('is_active', true)
            ->get();

        return $boards->filter(function (RankingBoard $board) use ($profile): bool {
            return match ($board->scope_level) {
                'global' => true,
                'region' => $profile !== null && $profile->region_id !== null && (int) $profile->region_id === (int) $board->region_id,
                'province' => $profile !== null && $profile->province_id !== null && (int) $profile->province_id === (int) $board->province_id,
                'city' => $profile !== null && $profile->city_id !== null && (int) $profile->city_id === (int) $board->city_id,
                'barangay' => false,
                default => false,
            };
        })->values();
    }

    private function applyRankingDelta(
        int $leaderboardId,
        int $playerProfileId,
        float $pointsDelta,
        bool $isWin,
        int $battleId,
        string $occurredAt,
        string $note,
        int $nextWinStreak
    ): void {
        $historyExists = RankingHistory::query()
            ->where('leaderboard_id', $leaderboardId)
            ->where('source_type', 'battle')
            ->where('source_id', $battleId)
            ->where('player_profile_id', $playerProfileId)
            ->lockForUpdate()
            ->exists();

        if ($historyExists) {
            return;
        }

        /** @var RankingScore $score */
        $score = RankingScore::query()
            ->lockForUpdate()
            ->firstOrCreate(
                [
                    'leaderboard_id' => $leaderboardId,
                    'player_profile_id' => $playerProfileId,
                ],
                [
                    'points' => 0,
                    'wins' => 0,
                    'losses' => 0,
                    'draws' => 0,
                    'matches_played' => 0,
                    'win_streak' => max(0, $nextWinStreak),
                    'rank_position' => null,
                    'last_activity_at' => $occurredAt,
                ]
            );

        $nextPoints = max(0.0, ((float) $score->points) + $pointsDelta);
        $score->points = $nextPoints;
        $score->wins = (int) $score->wins + ($isWin ? 1 : 0);
        $score->losses = (int) $score->losses + ($isWin ? 0 : 1);
        $score->matches_played = (int) $score->matches_played + 1;
        $score->win_streak = max(0, $nextWinStreak);
        $score->last_activity_at = $occurredAt;
        $score->save();

        RankingHistory::query()->create([
            'leaderboard_id' => $leaderboardId,
            'player_profile_id' => $playerProfileId,
            'source_type' => 'battle',
            'source_id' => $battleId,
            'points_delta' => $pointsDelta,
            'occurred_at' => $occurredAt,
            'note' => $note,
        ]);
    }

    private function recalculateBoardRanks(int $leaderboardId): void
    {
        $scoreIds = RankingScore::query()
            ->join('player_profiles', 'player_profiles.id', '=', 'ranking_scores.player_profile_id')
            ->where('leaderboard_id', $leaderboardId)
            ->orderByDesc('points')
            ->orderByDesc('wins')
            ->orderBy('losses')
            ->orderByDesc('last_activity_at')
            ->orderBy('player_profiles.id')
            ->pluck('ranking_scores.id')
            ->all();

        foreach ($scoreIds as $index => $scoreId) {
            RankingScore::query()
                ->where('id', (int) $scoreId)
                ->update(['rank_position' => $index + 1]);
        }
    }
}
