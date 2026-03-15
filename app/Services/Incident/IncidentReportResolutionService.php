<?php

namespace App\Services\Incident;

use App\Models\IncidentReport;
use App\Models\IncidentReportComment;
use App\Models\RankingBoard;
use App\Models\RankingHistory;
use App\Models\RankingScore;
use App\Models\RankingType;
use App\Models\User;
use App\Models\UserAddress;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;

class IncidentReportResolutionService
{
    public function resolve(
        IncidentReport $report,
        User $resolver,
        string $decision,
        string $note,
        ?float $penaltyPoints = null,
        ?float $reporterPenaltyPoints = null
    ): IncidentReport {
        return DB::transaction(function () use ($report, $resolver, $decision, $note, $penaltyPoints, $reporterPenaltyPoints): IncidentReport {
            /** @var IncidentReport $lockedReport */
            $lockedReport = IncidentReport::query()
                ->whereKey($report->id)
                ->lockForUpdate()
                ->firstOrFail();

            if (in_array($lockedReport->status, ['resolved', 'rejected', 'closed'], true)) {
                return $lockedReport->load(['reporterUser', 'reportedUser', 'resolvedByUser']);
            }

            if (
                $decision === 'resolved'
                && (float) ($penaltyPoints ?? 0.0) > 0.0
                && $lockedReport->source_type === 'battle'
                && $lockedReport->reported_user_id
            ) {
                $this->applyPenalty(
                    reportId: (int) $lockedReport->id,
                    userId: (int) $lockedReport->reported_user_id,
                    penaltyPoints: (float) $penaltyPoints
                );
            }

            if (
                $decision === 'resolved'
                && (float) ($reporterPenaltyPoints ?? 0.0) > 0.0
                && $lockedReport->reporter_user_id
            ) {
                $this->applyPenalty(
                    reportId: (int) $lockedReport->id,
                    userId: (int) $lockedReport->reporter_user_id,
                    penaltyPoints: (float) $reporterPenaltyPoints
                );
            }

            $lockedReport->status = $decision;
            $lockedReport->resolved_by_user_id = (int) $resolver->id;
            $lockedReport->resolved_at = now();
            $lockedReport->save();

            $penaltyLabel = (float) ($penaltyPoints ?? 0.0) > 0.0
                ? sprintf(' | penalty_points=%.2f', (float) $penaltyPoints)
                : '';

            $reporterPenaltyLabel = (float) ($reporterPenaltyPoints ?? 0.0) > 0.0
                ? sprintf(' | reporter_penalty_points=%.2f', (float) $reporterPenaltyPoints)
                : '';

            IncidentReportComment::query()->create([
                'report_id' => (int) $lockedReport->id,
                'author_user_id' => (int) $resolver->id,
                'comment' => sprintf(
                    'Decision: %s%s%s | %s',
                    strtoupper($decision),
                    $penaltyLabel,
                    $reporterPenaltyLabel,
                    $note
                ),
                'is_internal' => true,
            ]);

            return $lockedReport->load(['reporterUser', 'reportedUser', 'resolvedByUser']);
        });
    }

    private function applyPenalty(int $reportId, int $userId, float $penaltyPoints): void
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

        $boards = $this->boardsForUser((int) $ruleset->id, $userId);
        $now = now()->toDateTimeString();
        $touchedBoardIds = [];

        foreach ($boards as $board) {
            $historyExists = RankingHistory::query()
                ->where('leaderboard_id', (int) $board->id)
                ->where('source_type', 'manual_adjustment')
                ->where('source_id', $reportId)
                ->where('user_id', $userId)
                ->lockForUpdate()
                ->exists();

            if ($historyExists) {
                continue;
            }

            /** @var RankingScore $score */
            $score = RankingScore::query()
                ->lockForUpdate()
                ->firstOrCreate(
                    [
                        'leaderboard_id' => (int) $board->id,
                        'user_id' => $userId,
                    ],
                    [
                        'points' => 0,
                        'wins' => 0,
                        'losses' => 0,
                        'draws' => 0,
                        'matches_played' => 0,
                        'win_streak' => 0,
                        'rank_position' => null,
                        'last_activity_at' => $now,
                    ]
                );

            $currentPoints = (float) $score->points;
            $deduction = min($penaltyPoints, $currentPoints);
            $nextPoints = max(0.0, $currentPoints - $deduction);

            $score->points = $nextPoints;
            $score->last_activity_at = $now;
            $score->save();

            RankingHistory::query()->create([
                'leaderboard_id' => (int) $board->id,
                'user_id' => $userId,
                'source_type' => 'manual_adjustment',
                'source_id' => $reportId,
                'points_delta' => -1 * $deduction,
                'occurred_at' => $now,
                'note' => sprintf('Incident penalty #%d', $reportId),
            ]);

            $touchedBoardIds[(int) $board->id] = true;
        }

        foreach (array_keys($touchedBoardIds) as $boardId) {
            $this->recalculateBoardRanks((int) $boardId);
        }
    }

    /**
     * @return Collection<int, RankingBoard>
     */
    private function boardsForUser(int $rulesetId, int $userId): Collection
    {
        /** @var UserAddress|null $address */
        $address = UserAddress::query()->where('user_id', $userId)->first();

        /** @var Collection<int, RankingBoard> $boards */
        $boards = RankingBoard::query()
            ->where('ruleset_id', $rulesetId)
            ->where('is_active', true)
            ->get();

        return $boards->filter(function (RankingBoard $board) use ($address): bool {
            return match ($board->scope_level) {
                'global' => true,
                'region' => $address !== null && $address->region_id !== null && (int) $address->region_id === (int) $board->region_id,
                'province' => $address !== null && $address->province_id !== null && (int) $address->province_id === (int) $board->province_id,
                'city' => $address !== null && $address->city_id !== null && (int) $address->city_id === (int) $board->city_id,
                'barangay' => false,
                default => false,
            };
        })->values();
    }

    private function recalculateBoardRanks(int $leaderboardId): void
    {
        $scoreIds = RankingScore::query()
            ->join('users', 'users.id', '=', 'ranking_scores.user_id')
            ->where('leaderboard_id', $leaderboardId)
            ->orderByDesc('points')
            ->orderByDesc('wins')
            ->orderBy('losses')
            ->orderByDesc('last_activity_at')
            ->orderBy('users.id')
            ->pluck('ranking_scores.id')
            ->all();

        foreach ($scoreIds as $index => $scoreId) {
            RankingScore::query()
                ->where('id', (int) $scoreId)
                ->update(['rank_position' => $index + 1]);
        }
    }
}
