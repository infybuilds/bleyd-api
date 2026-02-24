<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Support\Facades\DB;

class ValidateCutoverCommand extends Command
{
    protected $signature = 'bleyd:validate-cutover
        {--legacy-connection=legacy_mysql : Legacy DB connection name}
        {--max-row-mismatches=0 : Maximum allowed row-count mismatches}
        {--allow-orphans=0 : Maximum allowed orphan rows across checks}
        {--json : Emit JSON summary}';

    protected $description = 'Validate Bleyd cutover parity and integrity between legacy and target schemas.';

    /**
     * @var array<string, array<string, mixed>>
     */
    private array $results = [];

    public function handle(): int
    {
        $legacyConnection = (string) $this->option('legacy-connection');
        $maxMismatches = max(0, (int) $this->option('max-row-mismatches'));
        $maxOrphans = max(0, (int) $this->option('allow-orphans'));
        $asJson = (bool) $this->option('json');

        try {
            $this->legacy($legacyConnection)->select('select 1');
            $this->target()->select('select 1');
        } catch (\Throwable $e) {
            $this->error('Database connectivity check failed: '.$e->getMessage());
            return self::FAILURE;
        }

        $this->results['row_counts'] = $this->checkRowCounts($legacyConnection);
        $this->results['orphans'] = $this->checkOrphans();
        $this->results['ranking'] = $this->checkRankingHealth();

        $rowMismatchCount = (int) ($this->results['row_counts']['mismatch_count'] ?? 0);
        $orphanTotal = (int) ($this->results['orphans']['total'] ?? 0);
        $rankingHealthOk = (bool) ($this->results['ranking']['ok'] ?? false);

        $passed = $rowMismatchCount <= $maxMismatches
            && $orphanTotal <= $maxOrphans
            && $rankingHealthOk;

        if ($asJson) {
            $this->line(json_encode([
                'passed' => $passed,
                'thresholds' => [
                    'max_row_mismatches' => $maxMismatches,
                    'max_orphans' => $maxOrphans,
                ],
                'results' => $this->results,
            ], JSON_PRETTY_PRINT));
        } else {
            $this->renderHumanOutput($maxMismatches, $maxOrphans, $passed);
        }

        return $passed ? self::SUCCESS : self::FAILURE;
    }

    /**
     * @return array<string, mixed>
     */
    private function checkRowCounts(string $legacyConnection): array
    {
        $pairs = [
            'users' => ['legacy' => 'users', 'target' => 'users'],
            'events -> tournaments' => ['legacy' => 'events', 'target' => 'tournaments'],
            'event_joiners -> tournament_players' => ['legacy' => 'event_joiners', 'target' => 'tournament_players'],
            'event_rounds -> tournament_rounds' => ['legacy' => 'event_rounds', 'target' => 'tournament_rounds'],
            'event_mathes -> tournament_matches' => ['legacy' => 'event_mathes', 'target' => 'tournament_matches'],
            'event_placements -> tournament_results' => ['legacy' => 'event_placements', 'target' => 'tournament_results'],
            'battles' => ['legacy' => 'battles', 'target' => 'battles'],
            'reports -> incident_reports (min expected)' => ['legacy' => 'reports', 'target' => 'incident_reports'],
            'report_comments -> incident_report_comments' => ['legacy' => 'report_comments', 'target' => 'incident_report_comments'],
            'users -> ranking_scores' => ['legacy' => 'users', 'target' => 'ranking_scores'],
        ];

        $rows = [];
        $mismatchCount = 0;

        foreach ($pairs as $mapping => $pair) {
            $legacyCount = (int) $this->legacy($legacyConnection)->table($pair['legacy'])->count();
            $targetCount = (int) $this->target()->table($pair['target'])->count();

            // incident_reports can be greater than reports because battle_reports are merged in.
            $ok = $mapping === 'reports -> incident_reports (min expected)'
                ? $targetCount >= $legacyCount
                : $legacyCount === $targetCount;

            if (! $ok) {
                $mismatchCount++;
            }

            $rows[] = [
                'mapping' => $mapping,
                'legacy' => $legacyCount,
                'target' => $targetCount,
                'status' => $ok ? 'ok' : 'mismatch',
            ];
        }

        return [
            'rows' => $rows,
            'mismatch_count' => $mismatchCount,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function checkOrphans(): array
    {
        $checks = [
            'tournament_players.user_id missing users' => (int) $this->target()->table('tournament_players as tp')
                ->leftJoin('users as u', 'u.id', '=', 'tp.user_id')
                ->whereNull('u.id')
                ->count(),
            'tournament_matches.round_id missing rounds' => (int) $this->target()->table('tournament_matches as tm')
                ->leftJoin('tournament_rounds as tr', 'tr.id', '=', 'tm.round_id')
                ->whereNotNull('tm.round_id')
                ->whereNull('tr.id')
                ->count(),
            'ranking_scores.user_id missing users' => (int) $this->target()->table('ranking_scores as rs')
                ->leftJoin('users as u', 'u.id', '=', 'rs.user_id')
                ->whereNull('u.id')
                ->count(),
            'incident_report_comments.report_id missing incident_reports' => (int) $this->target()->table('incident_report_comments as irc')
                ->leftJoin('incident_reports as ir', 'ir.id', '=', 'irc.report_id')
                ->whereNull('ir.id')
                ->count(),
        ];

        return [
            'checks' => $checks,
            'total' => array_sum($checks),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function checkRankingHealth(): array
    {
        $types = (int) $this->target()->table('ranking_types')->count();
        $boards = (int) $this->target()->table('ranking_boards')->count();
        $scores = (int) $this->target()->table('ranking_scores')->count();
        $history = (int) $this->target()->table('ranking_history')->count();

        $hasDuelRanking = $this->target()->table('ranking_types')->where('code', 'duel_ranking')->exists();
        $hasTournamentRanking = $this->target()->table('ranking_types')->where('code', 'tournament_ranking')->exists();

        $ok = $types > 0 && $boards > 0 && $scores > 0 && $history > 0 && $hasDuelRanking && $hasTournamentRanking;

        return [
            'types' => $types,
            'boards' => $boards,
            'scores' => $scores,
            'history' => $history,
            'has_duel_ranking' => $hasDuelRanking,
            'has_tournament_ranking' => $hasTournamentRanking,
            'ok' => $ok,
        ];
    }

    private function renderHumanOutput(int $maxMismatches, int $maxOrphans, bool $passed): void
    {
        $this->info('Cutover Validation Results');

        $rowCounts = $this->results['row_counts'];
        $this->table(['mapping', 'legacy', 'target', 'status'], $rowCounts['rows']);

        $orphanRows = [];
        foreach ($this->results['orphans']['checks'] as $label => $count) {
            $orphanRows[] = ['check' => $label, 'count' => $count];
        }
        $this->table(['check', 'count'], $orphanRows);

        $ranking = $this->results['ranking'];
        $this->line('Ranking health: '.json_encode($ranking));

        $this->line(sprintf('Thresholds: max_row_mismatches=%d, max_orphans=%d', $maxMismatches, $maxOrphans));
        $this->line(sprintf('Observed: row_mismatches=%d, orphan_total=%d', (int) $rowCounts['mismatch_count'], (int) $this->results['orphans']['total']));

        if ($passed) {
            $this->info('Cutover validation PASSED.');
        } else {
            $this->error('Cutover validation FAILED.');
        }
    }

    private function legacy(string $connection): ConnectionInterface
    {
        return DB::connection($connection);
    }

    private function target(): ConnectionInterface
    {
        return DB::connection(config('database.default'));
    }
}
