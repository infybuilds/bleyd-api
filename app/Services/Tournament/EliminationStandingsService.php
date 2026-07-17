<?php

namespace App\Services\Tournament;

use App\Models\Tournament;
use App\Models\TournamentMatch;
use App\Models\TournamentPlayer;
use App\Models\TournamentResult;
use Illuminate\Support\Collection;

class EliminationStandingsService
{
    /**
     * @return array<int, array<string, mixed>>
     */
    public function buildStandings(Tournament $tournament, ?array $participantIds = null, ?array $roundIds = null): array
    {
        $tournament->loadMissing('format');

        $participantIds = $participantIds !== null
            ? array_values(array_unique(array_filter(array_map('intval', $participantIds), static fn (int $id): bool => $id > 0)))
            : null;
        $roundIds = $roundIds !== null
            ? array_values(array_unique(array_filter(array_map('intval', $roundIds), static fn (int $id): bool => $id > 0)))
            : null;

        if (($participantIds !== null && $participantIds === []) || ($roundIds !== null && $roundIds === [])) {
            return [];
        }

        /** @var Collection<int, TournamentPlayer> $participants */
        $participants = TournamentPlayer::query()
            ->with('playerProfile')
            ->where('tournament_id', $tournament->id)
            ->where('column_num', 1)
            ->when($participantIds !== null, function ($query) use ($participantIds): void {
                $query->whereIn('id', $participantIds);
            })
            ->get()
            ->keyBy('id');

        if ($participants->isEmpty()) {
            return [];
        }

        /** @var Collection<int, TournamentMatch> $matches */
        $matches = TournamentMatch::query()
            ->with('round')
            ->where('tournament_id', $tournament->id)
            ->where('status', 'completed')
            ->when($roundIds !== null, function ($query) use ($roundIds): void {
                $query->whereIn('round_id', $roundIds);
            })
            ->orderBy('round_id')
            ->orderBy('match_number')
            ->orderBy('id')
            ->get();

        $stats = $this->buildParticipantStats($participants->keys()->all(), $matches);

        /** @var Collection<int, TournamentResult> $placements */
        $placements = TournamentResult::query()
            ->where('tournament_id', $tournament->id)
            ->when($participantIds !== null, function ($query) use ($participantIds): void {
                $query->whereIn('participant_id', $participantIds);
            })
            ->get()
            ->keyBy('participant_id');

        $activeIds = [];
        $inactiveIds = [];

        foreach ($participants as $participantId => $participant) {
            if ($participant->status === 'active') {
                $activeIds[] = (int) $participantId;

                continue;
            }

            $inactiveIds[] = (int) $participantId;
        }

        $rankMap = $this->buildInitialRankMap($placements, $activeIds);
        $this->inferTopRanksFromChampionshipMatch($participants, $matches, $rankMap);

        $nextRank = $rankMap === [] ? 1 : (max($rankMap) + 1);

        $unrankedActiveIds = array_values(array_filter(
            $activeIds,
            static fn (int $participantId): bool => ! isset($rankMap[$participantId])
        ));

        $formatName = $this->normalizeFormatName($tournament->format?->name);
        if ($formatName === 'double_elimination' || $formatName === 'double') {
            $nextRank = $this->rankDoubleEliminationParticipants(
                $unrankedActiveIds,
                $stats,
                $participants,
                $rankMap,
                $nextRank
            );
        } else {
            $nextRank = $this->rankSingleEliminationParticipants(
                $unrankedActiveIds,
                $stats,
                $participants,
                $rankMap,
                $nextRank
            );
        }

        $rows = [];
        foreach ($activeIds as $participantId) {
            $rows[] = $this->buildParticipantRow(
                $participants[$participantId],
                $stats[$participantId] ?? null,
                $rankMap[$participantId] ?? null
            );
        }

        usort($rows, static function (array $a, array $b): int {
            $aRank = isset($a['rank']) ? (int) $a['rank'] : PHP_INT_MAX;
            $bRank = isset($b['rank']) ? (int) $b['rank'] : PHP_INT_MAX;

            if ($aRank !== $bRank) {
                return $aRank <=> $bRank;
            }

            return strcasecmp((string) $a['participant_name'], (string) $b['participant_name']);
        });

        if ($inactiveIds !== []) {
            usort($inactiveIds, static function (int $aId, int $bId) use ($participants): int {
                $aName = $participants[$aId]->displayName();
                $bName = $participants[$bId]->displayName();

                return strcasecmp($aName, $bName);
            });

            foreach ($inactiveIds as $participantId) {
                $rows[] = $this->buildParticipantRow(
                    $participants[$participantId],
                    null,
                    null,
                    true
                );
            }
        }

        return $rows;
    }

    /**
     * @param  array<int, int|string>  $participantIds
     * @param  Collection<int, TournamentMatch>  $matches
     * @return array<int, array<string, mixed>>
     */
    private function buildParticipantStats(array $participantIds, Collection $matches): array
    {
        $stats = [];

        foreach ($participantIds as $participantId) {
            $pid = (int) $participantId;
            $stats[$pid] = [
                'wins' => 0,
                'losses' => 0,
                'draws' => 0,
                'points_diff' => 0,
                'history' => [],
                'main_elimination_round' => null,
                'second_loss_round' => null,
            ];
        }

        foreach ($matches as $match) {
            $p1Id = $match->participant1_id ? (int) $match->participant1_id : null;
            $p2Id = $match->participant2_id ? (int) $match->participant2_id : null;
            $roundNumber = $match->round ? (int) ($match->round->round_number ?? 0) : 0;
            $isPlacementMatch = ! empty($match->placement_match_for);

            if ($match->is_bye && ($p1Id || $p2Id)) {
                $byeParticipantId = $p1Id ?: $p2Id;
                if (! isset($stats[$byeParticipantId])) {
                    continue;
                }

                // BYE matches do not count as a win for W-L-D stats
                // (matches swiss/RR convention), but still appear in history.
                $stats[$byeParticipantId]['history'][] = 'BYE';

                continue;
            }

            if (! $p1Id || ! $p2Id || ! isset($stats[$p1Id], $stats[$p2Id])) {
                continue;
            }

            $p1Score = (int) ($match->participant1_score ?? 0);
            $p2Score = (int) ($match->participant2_score ?? 0);
            $stats[$p1Id]['points_diff'] += ($p1Score - $p2Score);
            $stats[$p2Id]['points_diff'] += ($p2Score - $p1Score);

            if (! $match->winner_player_id) {
                $stats[$p1Id]['draws'] += 1;
                $stats[$p2Id]['draws'] += 1;
                $stats[$p1Id]['history'][] = 'T';
                $stats[$p2Id]['history'][] = 'T';

                continue;
            }

            $winnerId = (int) $match->winner_player_id;
            $loserId = $winnerId === $p1Id ? $p2Id : $p1Id;
            if (! isset($stats[$winnerId], $stats[$loserId])) {
                continue;
            }

            $stats[$winnerId]['wins'] += 1;
            $stats[$loserId]['losses'] += 1;
            $stats[$winnerId]['history'][] = 'W';
            $stats[$loserId]['history'][] = 'L';

            if (! $isPlacementMatch) {
                $existingMainRound = $stats[$loserId]['main_elimination_round'];
                if ($existingMainRound === null || $roundNumber > $existingMainRound) {
                    $stats[$loserId]['main_elimination_round'] = $roundNumber;
                }

                if ($stats[$loserId]['losses'] >= 2) {
                    $existingSecondLossRound = $stats[$loserId]['second_loss_round'];
                    if ($existingSecondLossRound === null || $roundNumber > $existingSecondLossRound) {
                        $stats[$loserId]['second_loss_round'] = $roundNumber;
                    }
                }
            }
        }

        return $stats;
    }

    /**
     * @param  Collection<int, TournamentResult>  $placements
     * @param  array<int, int>  $activeIds
     * @return array<int, int>
     */
    private function buildInitialRankMap(Collection $placements, array $activeIds): array
    {
        $activeLookup = array_flip($activeIds);
        $rankMap = [];

        foreach ($placements as $placement) {
            $participantId = (int) $placement->participant_id;
            $rank = (int) $placement->placement;
            if ($participantId <= 0 || $rank <= 0) {
                continue;
            }

            if (! isset($activeLookup[$participantId])) {
                continue;
            }

            $rankMap[$participantId] = $rank;
        }

        return $rankMap;
    }

    /**
     * @param  Collection<int, TournamentPlayer>  $participants
     * @param  Collection<int, TournamentMatch>  $matches
     * @param  array<int, int>  $rankMap
     */
    private function inferTopRanksFromChampionshipMatch(Collection $participants, Collection $matches, array &$rankMap): void
    {
        $hasRank1 = in_array(1, $rankMap, true);
        $hasRank2 = in_array(2, $rankMap, true);

        if ($hasRank1 && $hasRank2) {
            return;
        }

        /** @var TournamentMatch|null $championship */
        $championship = $matches
            ->filter(function (TournamentMatch $match): bool {
                return ! empty($match->winner_player_id)
                    && empty($match->placement_match_for)
                    && empty($match->next_match_id);
            })
            ->sortByDesc(static fn (TournamentMatch $match): int => (int) ($match->round->round_number ?? 0))
            ->sortByDesc(static fn (TournamentMatch $match): int => (int) $match->id)
            ->first();

        if (! $championship || ! $championship->winner_player_id) {
            return;
        }

        $winnerId = (int) $championship->winner_player_id;
        if (isset($participants[$winnerId]) && ! in_array(1, $rankMap, true)) {
            $rankMap[$winnerId] = 1;
        }

        $p1Id = $championship->participant1_id ? (int) $championship->participant1_id : null;
        $p2Id = $championship->participant2_id ? (int) $championship->participant2_id : null;

        if (! $p1Id || ! $p2Id) {
            return;
        }

        $loserId = $winnerId === $p1Id ? $p2Id : $p1Id;
        if (isset($participants[$loserId]) && ! in_array(2, $rankMap, true)) {
            $rankMap[$loserId] = 2;
        }
    }

    /**
     * @param  array<int, int>  $participantIds
     * @param  array<int, array<string, mixed>>  $stats
     * @param  Collection<int, TournamentPlayer>  $participants
     * @param  array<int, int>  $rankMap
     */
    private function rankSingleEliminationParticipants(
        array $participantIds,
        array $stats,
        Collection $participants,
        array &$rankMap,
        int $nextRank
    ): int {
        usort($participantIds, function (int $aId, int $bId) use ($stats, $participants): int {
            $aRound = $stats[$aId]['main_elimination_round'] ?? -1;
            $bRound = $stats[$bId]['main_elimination_round'] ?? -1;
            if ($aRound !== $bRound) {
                return $bRound <=> $aRound;
            }

            $aWins = $stats[$aId]['wins'] ?? 0;
            $bWins = $stats[$bId]['wins'] ?? 0;
            if ($aWins !== $bWins) {
                return $bWins <=> $aWins;
            }

            $aDiff = $stats[$aId]['points_diff'] ?? 0;
            $bDiff = $stats[$bId]['points_diff'] ?? 0;
            if ($aDiff !== $bDiff) {
                return $bDiff <=> $aDiff;
            }

            $aSeed = $participants[$aId]->seed;
            $bSeed = $participants[$bId]->seed;

            return $this->seedSortValue($aSeed) <=> $this->seedSortValue($bSeed);
        });

        foreach ($participantIds as $participantId) {
            $rankMap[$participantId] = $nextRank++;
        }

        return $nextRank;
    }

    /**
     * @param  array<int, int>  $participantIds
     * @param  array<int, array<string, mixed>>  $stats
     * @param  Collection<int, TournamentPlayer>  $participants
     * @param  array<int, int>  $rankMap
     */
    private function rankDoubleEliminationParticipants(
        array $participantIds,
        array $stats,
        Collection $participants,
        array &$rankMap,
        int $nextRank
    ): int {
        $groups = [];

        foreach ($participantIds as $participantId) {
            $secondLossRound = $stats[$participantId]['second_loss_round'];
            $key = $secondLossRound !== null
                ? 'round_'.$secondLossRound
                : 'unresolved_'.$participantId;

            if (! isset($groups[$key])) {
                $groups[$key] = [
                    'second_loss_round' => $secondLossRound,
                    'participants' => [],
                ];
            }

            $groups[$key]['participants'][] = $participantId;
        }

        usort($groups, static function (array $a, array $b): int {
            $aRound = $a['second_loss_round'];
            $bRound = $b['second_loss_round'];

            if ($aRound === null && $bRound === null) {
                return 0;
            }
            if ($aRound === null) {
                return 1;
            }
            if ($bRound === null) {
                return -1;
            }

            return $bRound <=> $aRound;
        });

        foreach ($groups as $group) {
            $groupParticipantIds = $group['participants'];

            usort($groupParticipantIds, function (int $aId, int $bId) use ($stats, $participants): int {
                $aWins = $stats[$aId]['wins'] ?? 0;
                $bWins = $stats[$bId]['wins'] ?? 0;
                if ($aWins !== $bWins) {
                    return $bWins <=> $aWins;
                }

                $aDiff = $stats[$aId]['points_diff'] ?? 0;
                $bDiff = $stats[$bId]['points_diff'] ?? 0;
                if ($aDiff !== $bDiff) {
                    return $bDiff <=> $aDiff;
                }

                $aSeed = $participants[$aId]->seed;
                $bSeed = $participants[$bId]->seed;

                return $this->seedSortValue($aSeed) <=> $this->seedSortValue($bSeed);
            });

            if ($group['second_loss_round'] === null) {
                foreach ($groupParticipantIds as $participantId) {
                    $rankMap[$participantId] = $nextRank++;
                }

                continue;
            }

            foreach ($groupParticipantIds as $participantId) {
                $rankMap[$participantId] = $nextRank;
            }
            $nextRank += count($groupParticipantIds);
        }

        return $nextRank;
    }

    /**
     * @param  array<string, mixed>|null  $stats
     * @return array<string, mixed>
     */
    private function buildParticipantRow(
        TournamentPlayer $participant,
        ?array $stats,
        ?int $rank,
        bool $forceInactive = false
    ): array {
        $history = $stats && ! empty($stats['history'])
            ? implode(' ', $stats['history'])
            : '-';

        $status = $forceInactive ? 'inactive' : (string) ($participant->status ?? 'active');
        $isInactive = $status !== 'active';

        return [
            'rank' => $rank,
            'participant_id' => (int) $participant->id,
            'participant' => $participant,
            'participant_name' => $participant->displayName(),
            'challonge_user' => $participant->displayName(),
            'participant_type' => $participant->participant_type ?? TournamentPlayer::PARTICIPANT_REGISTERED,
            'is_guest' => $participant->isGuest(),
            'match_history' => $isInactive ? '-' : $history,
            'wins' => $isInactive ? 0 : (int) ($stats['wins'] ?? 0),
            'losses' => $isInactive ? 0 : (int) ($stats['losses'] ?? 0),
            'draws' => $isInactive ? 0 : (int) ($stats['draws'] ?? 0),
            'status' => $status,
            'score' => $isInactive ? 0 : (int) ($stats['wins'] ?? 0),
        ];
    }

    private function seedSortValue(?int $seed): int
    {
        return $seed ?? PHP_INT_MAX;
    }

    private function normalizeFormatName(?string $value): ?string
    {
        if (! is_string($value) || trim($value) === '') {
            return null;
        }

        $normalized = strtolower(trim($value));
        $normalized = str_replace(['-', ' '], '_', $normalized);
        $normalized = preg_replace('/_+/', '_', $normalized);

        return $normalized ?: null;
    }
}
