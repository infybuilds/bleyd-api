<?php

namespace App\Console\Commands;

use Carbon\Carbon;
use Illuminate\Console\Command;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\QueryException;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;

class BackfillPhase2Command extends Command
{
    protected $signature = 'bleyd:backfill-phase2
        {--from=20 : Start step (20-25)}
        {--to=25 : End step (20-25)}
        {--chunk=500 : Chunk size for reads/writes}
        {--dry-run : Simulate operations without writing}
        {--truncate-target : Truncate target domain tables before backfill}
        {--legacy-connection=legacy_mysql : Legacy DB connection name}';

    protected $description = 'Run Bleyd Phase 2 backfill (DB-20 to DB-25) from legacy database.';

    private string $legacyConnection = 'legacy_mysql';

    /**
     * @var array<string, array<string, mixed>>
     */
    private array $stepStats = [];

    /**
     * @var array<string, int>
     */
    private array $regionNameToId = [];

    /**
     * @var array<string, int>
     */
    private array $provinceNameToId = [];

    /**
     * @var array<string, int>
     */
    private array $cityNameToId = [];

    /**
     * @var array<string, int>
     */
    private array $tournamentUserToPlayerId = [];

    public function handle(): int
    {
        $from = (int) $this->option('from');
        $to = (int) $this->option('to');
        $chunk = max(1, (int) $this->option('chunk'));
        $dryRun = (bool) $this->option('dry-run');
        $truncate = (bool) $this->option('truncate-target');
        $this->legacyConnection = (string) $this->option('legacy-connection');

        if ($from < 20 || $from > 25 || $to < 20 || $to > 25 || $from > $to) {
            $this->error('Invalid step range. Use --from and --to within 20..25 and from <= to.');
            return self::FAILURE;
        }

        try {
            $this->legacy()->select('select 1');
            $this->target()->select('select 1');
        } catch (\Throwable $e) {
            $this->error('Database connectivity check failed: '.$e->getMessage());
            return self::FAILURE;
        }

        $this->line(sprintf(
            'Phase 2 backfill starting (steps DB-%d to DB-%d, chunk=%d, dry-run=%s, legacy-connection=%s)',
            $from,
            $to,
            $chunk,
            $dryRun ? 'yes' : 'no',
            $this->legacyConnection
        ));

        if ($truncate && ! $dryRun) {
            $this->warn('Truncating target domain tables before backfill...');
            $this->truncateTargetDomainTables();
        } elseif ($truncate && $dryRun) {
            $this->warn('Dry-run mode: truncate requested but skipped.');
        }

        try {
            if ($from <= 20 && $to >= 20) {
                $this->runStep('DB-20', fn () => $this->step20BackfillUsersAndAddresses($chunk, $dryRun));
            }

            if ($from <= 21 && $to >= 21) {
                $this->runStep('DB-21', fn () => $this->step21BackfillTournamentCore($chunk, $dryRun));
            }

            if ($from <= 22 && $to >= 22) {
                $this->runStep('DB-22', fn () => $this->step22BackfillBracketAndSettings($chunk, $dryRun));
            }

            if ($from <= 23 && $to >= 23) {
                $this->runStep('DB-23', fn () => $this->step23BackfillBattlesAndIncidents($chunk, $dryRun));
            }

            if ($from <= 24 && $to >= 24) {
                $this->runStep('DB-24', fn () => $this->step24BootstrapRanking($chunk, $dryRun));
            }

            if ($from <= 25 && $to >= 25) {
                $this->runStep('DB-25', fn () => $this->step25Reconcile());
            }
        } catch (QueryException $e) {
            $this->error('Query failed: '.$e->getMessage());
            return self::FAILURE;
        } catch (\Throwable $e) {
            $this->error('Backfill failed: '.$e->getMessage());
            return self::FAILURE;
        }

        $this->printSummary();

        return self::SUCCESS;
    }

    private function runStep(string $step, callable $callback): void
    {
        $this->info("Running {$step}...");
        $startedAt = microtime(true);

        $stats = $callback();

        $duration = round(microtime(true) - $startedAt, 2);
        $stats = is_array($stats) ? $stats : [];
        $stats['duration_seconds'] = $duration;

        $this->stepStats[$step] = $stats;

        $this->info("{$step} complete ({$duration}s)");
    }

    /**
     * DB-20
     *
     * @return array<string, mixed>
     */
    private function step20BackfillUsersAndAddresses(int $chunk, bool $dryRun): array
    {
        $regionCount = $this->upsertRegions($chunk, $dryRun);
        $provinceCount = $this->upsertProvinces($chunk, $dryRun);
        $cityCount = $this->upsertCities($chunk, $dryRun);

        $this->buildLocationLookupMaps();

        $duplicateSummary = $this->checkLegacyUserUniqueness();
        if ($duplicateSummary['email_duplicates'] > 0 || $duplicateSummary['username_duplicates'] > 0) {
            $this->warn('Legacy uniqueness issues detected (recommended to resolve before full cutover): '.json_encode($duplicateSummary));
        }

        $usersCount = $this->upsertUsers($chunk, $dryRun);
        [$addressCount, $addressWarnings] = $this->upsertUserAddresses($chunk, $dryRun);

        return [
            'regions' => $regionCount,
            'provinces' => $provinceCount,
            'cities' => $cityCount,
            'users' => $usersCount,
            'user_addresses' => $addressCount,
            'address_unresolved_refs' => $addressWarnings,
            'legacy_duplicate_summary' => $duplicateSummary,
        ];
    }

    /**
     * DB-21
     *
     * @return array<string, mixed>
     */
    private function step21BackfillTournamentCore(int $chunk, bool $dryRun): array
    {
        $categories = $this->upsertTournamentCategories($chunk, $dryRun);
        $types = $this->upsertTournamentTypes($chunk, $dryRun);
        $formats = $this->upsertTournamentFormats($chunk, $dryRun);
        $requests = $this->upsertTournamentRequests($chunk, $dryRun);
        $tournaments = $this->upsertTournaments($chunk, $dryRun);
        $registrations = $this->upsertTournamentRegistrations($chunk, $dryRun);
        $players = $this->upsertTournamentPlayers($chunk, $dryRun);

        return [
            'tournament_categories' => $categories,
            'tournament_types' => $types,
            'tournament_formats' => $formats,
            'tournament_requests' => $requests,
            'tournaments' => $tournaments,
            'tournament_registrations' => $registrations,
            'tournament_players' => $players,
        ];
    }

    /**
     * DB-22
     *
     * @return array<string, mixed>
     */
    private function step22BackfillBracketAndSettings(int $chunk, bool $dryRun): array
    {
        $groups = $this->upsertTournamentGroups($chunk, $dryRun);
        $this->hydrateTournamentUserPlayerMap();
        $updatedPlayerGroups = $this->hydrateTournamentPlayerGroupIds($chunk, $dryRun);
        $groupMembers = $this->upsertTournamentGroupMembers($chunk, $dryRun);
        $rounds = $this->upsertTournamentRounds($chunk, $dryRun);
        $stations = $this->upsertTournamentStations($chunk, $dryRun);
        $matches = $this->upsertTournamentMatches($chunk, $dryRun);
        $results = $this->upsertTournamentResults($chunk, $dryRun);

        $swiss = $this->upsertSwissSettings($chunk, $dryRun);
        $roundRobin = $this->upsertRoundRobinSettings($chunk, $dryRun);
        $doubleElim = $this->upsertDoubleElimSettings($chunk, $dryRun);
        $doubleStage = $this->upsertDoubleStageSettings($chunk, $dryRun);

        $winnerUpdates = $this->hydrateTournamentWinnerPlayerIds($chunk, $dryRun);

        return [
            'tournament_groups' => $groups,
            'tournament_players_group_updates' => $updatedPlayerGroups,
            'tournament_group_members' => $groupMembers,
            'tournament_rounds' => $rounds,
            'tournament_stations' => $stations,
            'tournament_matches' => $matches,
            'tournament_results' => $results,
            'tournament_swiss_settings' => $swiss,
            'tournament_round_robin_settings' => $roundRobin,
            'tournament_double_elim_settings' => $doubleElim,
            'tournament_double_stage_settings' => $doubleStage,
            'tournament_winner_player_updates' => $winnerUpdates,
        ];
    }

    /**
     * DB-23
     *
     * @return array<string, mixed>
     */
    private function step23BackfillBattlesAndIncidents(int $chunk, bool $dryRun): array
    {
        $battles = $this->upsertBattles($chunk, $dryRun);
        $incidentFromReports = $this->upsertIncidentReportsFromReports($chunk, $dryRun);
        $incidentFromBattleReports = $this->upsertIncidentReportsFromBattleReports($chunk, $dryRun);
        $incidentComments = $this->upsertIncidentComments($chunk, $dryRun);

        return [
            'battles' => $battles,
            'incident_reports_from_reports' => $incidentFromReports,
            'incident_reports_from_battle_reports' => $incidentFromBattleReports,
            'incident_report_comments' => $incidentComments,
        ];
    }

    /**
     * DB-24
     *
     * @return array<string, mixed>
     */
    private function step24BootstrapRanking(int $chunk, bool $dryRun): array
    {
        $types = $this->seedRankingTypes($dryRun);
        $boardId = $this->ensureDuelRankingGlobalBoard($dryRun);

        $scores = $this->bootstrapRankingScores($boardId, $chunk, $dryRun);
        $history = $this->bootstrapRankingHistory($boardId, $chunk, $dryRun);

        if (! $dryRun) {
            $this->recalculateRankingPositions($boardId);
        }

        return [
            'ranking_types_seeded' => $types,
            'duel_ranking_global_board_id' => $boardId,
            'ranking_scores_bootstrapped' => $scores,
            'ranking_history_bootstrapped' => $history,
        ];
    }

    /**
     * DB-25
     *
     * @return array<string, mixed>
     */
    private function step25Reconcile(): array
    {
        $pairs = [
            'users' => ['legacy' => 'users', 'target' => 'users'],
            'regions' => ['legacy' => 'regions', 'target' => 'regions'],
            'provinces' => ['legacy' => 'provinces', 'target' => 'provinces'],
            'cities' => ['legacy' => 'cities', 'target' => 'cities'],
            'event_categories -> tournament_categories' => ['legacy' => 'event_categories', 'target' => 'tournament_categories'],
            'event_types -> tournament_types' => ['legacy' => 'event_types', 'target' => 'tournament_types'],
            'event_formats -> tournament_formats' => ['legacy' => 'event_formats', 'target' => 'tournament_formats'],
            'event_requests -> tournament_requests' => ['legacy' => 'event_requests', 'target' => 'tournament_requests'],
            'events -> tournaments' => ['legacy' => 'events', 'target' => 'tournaments'],
            'event_registrations -> tournament_registrations' => ['legacy' => 'event_registrations', 'target' => 'tournament_registrations'],
            'event_joiners -> tournament_players' => ['legacy' => 'event_joiners', 'target' => 'tournament_players'],
            'event_groups -> tournament_groups' => ['legacy' => 'event_groups', 'target' => 'tournament_groups'],
            'event_group_members -> tournament_group_members' => ['legacy' => 'event_group_members', 'target' => 'tournament_group_members'],
            'event_rounds -> tournament_rounds' => ['legacy' => 'event_rounds', 'target' => 'tournament_rounds'],
            'event_mathes -> tournament_matches' => ['legacy' => 'event_mathes', 'target' => 'tournament_matches'],
            'event_placements -> tournament_results' => ['legacy' => 'event_placements', 'target' => 'tournament_results'],
            'event_stations -> tournament_stations' => ['legacy' => 'event_stations', 'target' => 'tournament_stations'],
            'event_swiss_settings -> tournament_swiss_settings' => ['legacy' => 'event_swiss_settings', 'target' => 'tournament_swiss_settings'],
            'event_round_robin_settings -> tournament_round_robin_settings' => ['legacy' => 'event_round_robin_settings', 'target' => 'tournament_round_robin_settings'],
            'event_double_elim_settings -> tournament_double_elim_settings' => ['legacy' => 'event_double_elim_settings', 'target' => 'tournament_double_elim_settings'],
            'event_double_stage_settings -> tournament_double_stage_settings' => ['legacy' => 'event_double_stage_settings', 'target' => 'tournament_double_stage_settings'],
            'battles' => ['legacy' => 'battles', 'target' => 'battles'],
            'report_comments -> incident_report_comments' => ['legacy' => 'report_comments', 'target' => 'incident_report_comments'],
        ];

        $rows = [];
        $mismatchCount = 0;

        foreach ($pairs as $label => $pair) {
            $legacyCount = $this->legacy()->table($pair['legacy'])->count();
            $targetCount = $this->target()->table($pair['target'])->count();
            $ok = $legacyCount === $targetCount;
            if (! $ok) {
                $mismatchCount++;
            }

            $rows[] = [
                'mapping' => $label,
                'legacy' => $legacyCount,
                'target' => $targetCount,
                'status' => $ok ? 'ok' : 'mismatch',
            ];
        }

        $this->table(['mapping', 'legacy', 'target', 'status'], $rows);

        $orphanChecks = [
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
        ];

        foreach ($orphanChecks as $check => $count) {
            $this->line(sprintf('%s: %d', $check, $count));
        }

        return [
            'row_count_mismatches' => $mismatchCount,
            'orphan_checks' => $orphanChecks,
        ];
    }

    private function truncateTargetDomainTables(): void
    {
        $tables = [
            'ranking_history',
            'ranking_scores',
            'ranking_boards',
            'ranking_types',
            'incident_report_comments',
            'incident_reports',
            'battles',
            'tournament_double_stage_settings',
            'tournament_double_elim_settings',
            'tournament_round_robin_settings',
            'tournament_swiss_settings',
            'tournament_results',
            'tournament_matches',
            'tournament_stations',
            'tournament_rounds',
            'tournament_group_members',
            'tournament_groups',
            'tournament_players',
            'tournament_registrations',
            'tournament_requests',
            'tournaments',
            'tournament_formats',
            'tournament_types',
            'tournament_categories',
            'user_addresses',
            'barangays',
            'cities',
            'provinces',
            'regions',
            'personal_access_tokens',
            'users',
        ];

        $this->target()->statement('SET FOREIGN_KEY_CHECKS=0');
        try {
            foreach ($tables as $table) {
                $this->target()->table($table)->truncate();
            }
        } finally {
            $this->target()->statement('SET FOREIGN_KEY_CHECKS=1');
        }
    }

    private function upsertRegions(int $chunk, bool $dryRun): int
    {
        $count = 0;

        $this->legacy()->table('regions')->orderBy('id')->chunkById($chunk, function ($rows) use (&$count, $dryRun): void {
            $payload = [];
            foreach ($rows as $row) {
                $payload[] = [
                    'id' => (int) $row->id,
                    'psgc_code' => $this->cleanString($row->psgc_code),
                    'name' => $this->cleanString($row->description) ?? 'Unknown Region',
                    'country_code' => $this->cleanString($row->country_code) ?? 'PH',
                    'is_active' => (bool) ((int) ($row->is_enable ?? 0)),
                    'created_at' => $this->toDateTime($row->created_at) ?? now(),
                    'updated_at' => $this->toDateTime($row->updated_at) ?? now(),
                ];
            }

            if (! $dryRun && ! empty($payload)) {
                $this->target()->table('regions')->upsert(
                    $payload,
                    ['id'],
                    ['psgc_code', 'name', 'country_code', 'is_active', 'created_at', 'updated_at']
                );
            }

            $count += count($payload);
        }, 'id');

        return $count;
    }

    private function upsertProvinces(int $chunk, bool $dryRun): int
    {
        $count = 0;

        $this->legacy()->table('provinces')->orderBy('id')->chunkById($chunk, function ($rows) use (&$count, $dryRun): void {
            $payload = [];
            foreach ($rows as $row) {
                $payload[] = [
                    'id' => (int) $row->id,
                    'region_id' => $this->toPositiveIntOrNull($row->region_id),
                    'psgc_code' => $this->cleanString($row->psgc_code),
                    'name' => $this->cleanString($row->description) ?? 'Unknown Province',
                    'is_active' => (bool) ((int) ($row->is_enable ?? 0)),
                    'created_at' => $this->toDateTime($row->created_at) ?? now(),
                    'updated_at' => $this->toDateTime($row->updated_at) ?? now(),
                ];
            }

            if (! $dryRun && ! empty($payload)) {
                $this->target()->table('provinces')->upsert(
                    $payload,
                    ['id'],
                    ['region_id', 'psgc_code', 'name', 'is_active', 'created_at', 'updated_at']
                );
            }

            $count += count($payload);
        }, 'id');

        return $count;
    }

    private function upsertCities(int $chunk, bool $dryRun): int
    {
        $count = 0;

        $this->legacy()->table('cities')->orderBy('id')->chunkById($chunk, function ($rows) use (&$count, $dryRun): void {
            $payload = [];
            foreach ($rows as $row) {
                $payload[] = [
                    'id' => (int) $row->id,
                    'region_id' => $this->toPositiveIntOrNull($row->region_id),
                    'province_id' => $this->toPositiveIntOrNull($row->province_id),
                    'psgc_code' => $this->cleanString($row->psgc_code),
                    'name' => $this->cleanString($row->city_name) ?? 'Unknown City',
                    'is_active' => (bool) ((int) ($row->is_enable ?? 0)),
                    'created_at' => $this->toDateTime($row->created_at) ?? now(),
                    'updated_at' => $this->toDateTime($row->updated_at) ?? now(),
                ];
            }

            if (! $dryRun && ! empty($payload)) {
                $this->target()->table('cities')->upsert(
                    $payload,
                    ['id'],
                    ['region_id', 'province_id', 'psgc_code', 'name', 'is_active', 'created_at', 'updated_at']
                );
            }

            $count += count($payload);
        }, 'id');

        return $count;
    }

    private function buildLocationLookupMaps(): void
    {
        $this->regionNameToId = $this->target()->table('regions')
            ->select(['id', 'name'])
            ->get()
            ->mapWithKeys(fn ($row) => [$this->normalizeLookupKey($row->name) => (int) $row->id])
            ->all();

        $this->provinceNameToId = $this->target()->table('provinces')
            ->select(['id', 'name'])
            ->get()
            ->mapWithKeys(fn ($row) => [$this->normalizeLookupKey($row->name) => (int) $row->id])
            ->all();

        $this->cityNameToId = $this->target()->table('cities')
            ->select(['id', 'name'])
            ->get()
            ->mapWithKeys(fn ($row) => [$this->normalizeLookupKey($row->name) => (int) $row->id])
            ->all();
    }

    /**
     * @return array<string, int>
     */
    private function checkLegacyUserUniqueness(): array
    {
        $emailDup = (int) $this->legacy()->table('users')
            ->selectRaw('email, COUNT(*) as c')
            ->whereNotNull('email')
            ->where('email', '!=', '')
            ->groupBy('email')
            ->havingRaw('COUNT(*) > 1')
            ->count();

        $usernameDup = (int) $this->legacy()->table('users')
            ->selectRaw('LOWER(TRIM(username)) as username_key, COUNT(*) as c')
            ->whereNotNull('username')
            ->whereRaw("TRIM(username) != ''")
            ->groupBy('username_key')
            ->havingRaw('COUNT(*) > 1')
            ->count();

        return [
            'email_duplicates' => $emailDup,
            'username_duplicates' => $usernameDup,
        ];
    }

    private function upsertUsers(int $chunk, bool $dryRun): int
    {
        $count = 0;

        $this->legacy()->table('users')->orderBy('id')->chunkById($chunk, function ($rows) use (&$count, $dryRun): void {
            $payload = [];
            foreach ($rows as $row) {
                $id = (int) $row->id;
                $name = $this->cleanString($row->name) ?? "Legacy User {$id}";
                $email = $this->cleanString($row->email) ?? "legacy-user-{$id}@example.invalid";
                $username = $this->cleanString($row->username);
                $password = $this->cleanString($row->password) ?? '$2y$12$r6hNqTR0Enwkg6fAiIkbKuQxmsR4yqf3tM9YJgM0V0Yw4f6imHCQm';

                $payload[] = [
                    'id' => $id,
                    'name' => $name,
                    'username' => $username,
                    'email' => $email,
                    'email_verified_at' => $this->toDateTime($row->email_verified_at),
                    'password' => $password,
                    'remember_token' => $this->cleanString($row->remember_token),
                    'created_at' => $this->toDateTime($row->created_at) ?? now(),
                    'updated_at' => $this->toDateTime($row->updated_at) ?? now(),
                ];
            }

            if (! $dryRun && ! empty($payload)) {
                $this->target()->table('users')->upsert(
                    $payload,
                    ['id'],
                    ['name', 'username', 'email', 'email_verified_at', 'password', 'remember_token', 'created_at', 'updated_at']
                );
            }

            $count += count($payload);
        }, 'id');

        return $count;
    }

    /**
     * @return array{0:int,1:int}
     */
    private function upsertUserAddresses(int $chunk, bool $dryRun): array
    {
        $count = 0;
        $unresolved = 0;

        $this->legacy()->table('users')->orderBy('id')->chunkById($chunk, function ($rows) use (&$count, &$unresolved, $dryRun): void {
            $payload = [];
            foreach ($rows as $row) {
                $regionId = $this->resolveLocationId('region', $row->region);
                $provinceId = $this->resolveLocationId('province', $row->province);
                $cityId = $this->resolveLocationId('city', $row->city);

                if (($row->region || $row->province || $row->city) && (! $regionId && ! $provinceId && ! $cityId)) {
                    $unresolved++;
                }

                $payload[] = [
                    'user_id' => (int) $row->id,
                    'region_id' => $regionId,
                    'province_id' => $provinceId,
                    'city_id' => $cityId,
                    'created_at' => $this->toDateTime($row->created_at) ?? now(),
                    'updated_at' => $this->toDateTime($row->updated_at) ?? now(),
                ];
            }

            if (! $dryRun && ! empty($payload)) {
                $this->target()->table('user_addresses')->upsert(
                    $payload,
                    ['user_id'],
                    ['region_id', 'province_id', 'city_id', 'created_at', 'updated_at']
                );
            }

            $count += count($payload);
        }, 'id');

        return [$count, $unresolved];
    }

    private function upsertTournamentCategories(int $chunk, bool $dryRun): int
    {
        $count = 0;

        $this->legacy()->table('event_categories')->orderBy('id')->chunkById($chunk, function ($rows) use (&$count, $dryRun): void {
            $payload = [];
            foreach ($rows as $row) {
                $payload[] = [
                    'id' => (int) $row->id,
                    'name' => $this->cleanString($row->name) ?? 'Uncategorized',
                    'status' => strtoupper((string) $row->status) === 'INACTIVE' ? 'inactive' : 'active',
                    'created_at' => $this->toDateTime($row->created_at) ?? now(),
                    'updated_at' => $this->toDateTime($row->updated_at) ?? now(),
                ];
            }

            if (! $dryRun && ! empty($payload)) {
                $this->target()->table('tournament_categories')->upsert(
                    $payload,
                    ['id'],
                    ['name', 'status', 'created_at', 'updated_at']
                );
            }

            $count += count($payload);
        }, 'id');

        return $count;
    }

    private function upsertTournamentTypes(int $chunk, bool $dryRun): int
    {
        return $this->upsertNameOnlyLegacyTable('event_types', 'tournament_types', $chunk, $dryRun);
    }

    private function upsertTournamentFormats(int $chunk, bool $dryRun): int
    {
        return $this->upsertNameOnlyLegacyTable('event_formats', 'tournament_formats', $chunk, $dryRun);
    }

    private function upsertNameOnlyLegacyTable(string $legacyTable, string $targetTable, int $chunk, bool $dryRun): int
    {
        $count = 0;

        $this->legacy()->table($legacyTable)->orderBy('id')->chunkById($chunk, function ($rows) use (&$count, $dryRun, $targetTable): void {
            $payload = [];
            foreach ($rows as $row) {
                $payload[] = [
                    'id' => (int) $row->id,
                    'name' => $this->cleanString($row->name) ?? 'Unknown',
                    'created_at' => $this->toDateTime($row->created_at) ?? now(),
                    'updated_at' => $this->toDateTime($row->updated_at) ?? now(),
                ];
            }

            if (! $dryRun && ! empty($payload)) {
                $this->target()->table($targetTable)->upsert($payload, ['id'], ['name', 'created_at', 'updated_at']);
            }

            $count += count($payload);
        }, 'id');

        return $count;
    }

    private function upsertTournamentRequests(int $chunk, bool $dryRun): int
    {
        $count = 0;

        $statusMap = [
            'FOR VERIFICATION' => 'for_verification',
            'APPROVED' => 'approved',
            'DECLINE' => 'declined',
            'DECLINED' => 'declined',
            'EXPIRED' => 'expired',
        ];

        $this->legacy()->table('event_requests')->orderBy('id')->chunkById($chunk, function ($rows) use (&$count, $dryRun, $statusMap): void {
            $payload = [];
            foreach ($rows as $row) {
                $payload[] = [
                    'id' => (int) $row->id,
                    'requester_user_id' => (int) $row->user_id,
                    'status' => $statusMap[strtoupper((string) $row->status)] ?? 'for_verification',
                    'expires_on' => $this->toDate($row->expiration),
                    'created_at' => $this->toDateTime($row->created_at) ?? now(),
                    'updated_at' => $this->toDateTime($row->updated_at) ?? now(),
                ];
            }

            if (! $dryRun && ! empty($payload)) {
                $this->target()->table('tournament_requests')->upsert(
                    $payload,
                    ['id'],
                    ['requester_user_id', 'status', 'expires_on', 'created_at', 'updated_at']
                );
            }

            $count += count($payload);
        }, 'id');

        return $count;
    }

    private function upsertTournaments(int $chunk, bool $dryRun): int
    {
        $count = 0;

        $statusMap = [
            'ACTIVE' => 'registration_open',
            'INACTIVE' => 'cancelled',
            'EVENT-END' => 'completed',
            'ONGOING' => 'ongoing',
        ];

        $this->legacy()->table('events')->orderBy('id')->chunkById($chunk, function ($rows) use (&$count, $dryRun, $statusMap): void {
            $payload = [];
            foreach ($rows as $row) {
                $payload[] = [
                    'id' => (int) $row->id,
                    'organizer_user_id' => (int) $row->user_id,
                    'category_id' => $this->toPositiveIntOrNull($row->category_id),
                    'type_id' => $this->toPositiveIntOrNull($row->event_type_id),
                    'format_id' => $this->toPositiveIntOrNull($row->event_format_id),
                    'winner_player_id' => null,
                    'title' => $this->cleanString($row->event_title) ?? 'Untitled Tournament',
                    'summary' => $this->cleanString($row->event_summary),
                    'description' => $this->cleanString($row->description),
                    'banner_path' => $this->cleanString($row->picture),
                    'status' => $statusMap[strtoupper((string) $row->status)] ?? 'draft',
                    'starts_at' => $this->toDateTime($row->date_start),
                    'ends_at' => $this->toDateTime($row->date_end),
                    'max_players' => $this->toPositiveIntOrNull($row->max_participants),
                    'has_placement_matches' => (bool) ((int) ($row->has_placement_matches ?? 0)),
                    'placement_match_start' => $this->toPositiveIntOrNull($row->placement_match_start),
                    'auto_assign_stations' => (bool) ((int) ($row->auto_assign_stations ?? 0)),
                    'region_id' => $this->resolveLocationId('region', $row->region),
                    'province_id' => $this->resolveLocationId('province', $row->province),
                    'city_id' => $this->resolveLocationId('city', $row->city),
                    'created_at' => $this->toDateTime($row->created_at) ?? now(),
                    'updated_at' => $this->toDateTime($row->updated_at) ?? now(),
                ];
            }

            if (! $dryRun && ! empty($payload)) {
                $this->target()->table('tournaments')->upsert(
                    $payload,
                    ['id'],
                    [
                        'organizer_user_id', 'category_id', 'type_id', 'format_id', 'winner_player_id',
                        'title', 'summary', 'description', 'banner_path', 'status', 'starts_at', 'ends_at',
                        'max_players', 'has_placement_matches', 'placement_match_start', 'auto_assign_stations',
                        'region_id', 'province_id', 'city_id', 'created_at', 'updated_at',
                    ]
                );
            }

            $count += count($payload);
        }, 'id');

        return $count;
    }

    private function upsertTournamentRegistrations(int $chunk, bool $dryRun): int
    {
        $count = 0;

        $this->legacy()->table('event_registrations')->orderBy('id')->chunkById($chunk, function ($rows) use (&$count, $dryRun): void {
            $payload = [];
            foreach ($rows as $row) {
                $payload[] = [
                    'id' => (int) $row->id,
                    'tournament_id' => (int) $row->event_id,
                    'registration_type' => in_array($row->registration_type, ['manual', 'open_signup'], true) ? $row->registration_type : 'manual',
                    'fee_type' => in_array($row->fee_type, ['free', 'paid'], true) ? $row->fee_type : 'free',
                    'fee_amount' => $row->fee_amount,
                    'require_payment' => (bool) ((int) ($row->require_payment ?? 0)),
                    'require_check_in' => (bool) ((int) ($row->require_check_in ?? 0)),
                    'check_in_duration' => $this->toPositiveIntOrNull($row->check_in_duration),
                    'check_in_admin_only' => (bool) ((int) ($row->check_in_admin_only ?? 0)),
                    'check_in_closed_at' => $this->toDateTime($row->check_in_closed_at),
                    'is_tentative' => (bool) ((int) ($row->is_tentative ?? 0)),
                    'timezone' => $this->cleanString($row->timezone),
                    'registration_start_at' => $this->toDateTime($row->registration_start_at),
                    'created_at' => $this->toDateTime($row->created_at) ?? now(),
                    'updated_at' => $this->toDateTime($row->updated_at) ?? now(),
                ];
            }

            if (! $dryRun && ! empty($payload)) {
                $this->target()->table('tournament_registrations')->upsert(
                    $payload,
                    ['id'],
                    [
                        'tournament_id', 'registration_type', 'fee_type', 'fee_amount', 'require_payment',
                        'require_check_in', 'check_in_duration', 'check_in_admin_only', 'check_in_closed_at',
                        'is_tentative', 'timezone', 'registration_start_at', 'created_at', 'updated_at',
                    ]
                );
            }

            $count += count($payload);
        }, 'id');

        return $count;
    }

    private function upsertTournamentPlayers(int $chunk, bool $dryRun): int
    {
        $count = 0;

        $statusMap = [
            'ACTIVE' => 'active',
            'DISQUALIFIED' => 'disqualified',
            'CANCEL' => 'cancelled',
            'PENDING' => 'pending',
            'DENIED' => 'denied',
            'INACTIVE' => 'inactive',
        ];

        $this->legacy()->table('event_joiners')->orderBy('id')->chunkById($chunk, function ($rows) use (&$count, $dryRun, $statusMap): void {
            $payload = [];
            foreach ($rows as $row) {
                $payload[] = [
                    'id' => (int) $row->id,
                    'tournament_id' => (int) $row->event_id,
                    'user_id' => (int) $row->user_id,
                    'category_id' => $this->toPositiveIntOrNull($row->category_id),
                    'group_id' => null,
                    'seed' => $this->toPositiveIntOrNull($row->seed),
                    'status' => $statusMap[strtoupper((string) $row->status)] ?? 'pending',
                    'wins' => max(0, (int) ($row->wins ?? 0)),
                    'losses' => max(0, (int) ($row->loses ?? 0)),
                    'draws' => max(0, (int) ($row->draws ?? 0)),
                    'column_num' => max(1, (int) ($row->column_num ?? 1)),
                    'table_order' => $this->toPositiveIntOrNull($row->tbl_order),
                    'group_number' => $this->toPositiveIntOrNull($row->group_number),
                    'final_rank' => $this->toPositiveIntOrNull($row->final_rank),
                    'eliminated' => (bool) ((int) ($row->eliminated ?? 0)),
                    'bracket' => strtoupper((string) $row->bracket) === 'LOWER' ? 'lower' : 'upper',
                    'double_mode' => $this->cleanString($row->double_mode),
                    'double_win' => (bool) ((int) ($row->double_win ?? 0)),
                    'double_lose' => (bool) ((int) ($row->double_lose ?? 0)),
                    'score' => $row->score,
                    'checked_in_at' => $this->toDateTime($row->checked_in_at),
                    'checked_in_by' => $this->toPositiveIntOrNull($row->checked_in_by),
                    'payment_proof_path' => $this->cleanString($row->payment_picture),
                    'created_at' => $this->toDateTime($row->created_at) ?? now(),
                    'updated_at' => $this->toDateTime($row->updated_at) ?? now(),
                ];
            }

            if (! $dryRun && ! empty($payload)) {
                $this->target()->table('tournament_players')->upsert(
                    $payload,
                    ['id'],
                    [
                        'tournament_id', 'user_id', 'category_id', 'group_id', 'seed', 'status', 'wins', 'losses',
                        'draws', 'column_num', 'table_order', 'group_number', 'final_rank', 'eliminated', 'bracket',
                        'double_mode', 'double_win', 'double_lose', 'score', 'checked_in_at', 'checked_in_by',
                        'payment_proof_path', 'created_at', 'updated_at',
                    ]
                );
            }

            $count += count($payload);
        }, 'id');

        return $count;
    }

    private function upsertTournamentGroups(int $chunk, bool $dryRun): int
    {
        $count = 0;

        $this->legacy()->table('event_groups')->orderBy('id')->chunkById($chunk, function ($rows) use (&$count, $dryRun): void {
            $payload = [];
            foreach ($rows as $row) {
                $payload[] = [
                    'id' => (int) $row->id,
                    'tournament_id' => (int) $row->event_id,
                    'name' => $this->cleanString($row->name) ?? 'Group',
                    'created_at' => $this->toDateTime($row->created_at) ?? now(),
                    'updated_at' => $this->toDateTime($row->updated_at) ?? now(),
                ];
            }

            if (! $dryRun && ! empty($payload)) {
                $this->target()->table('tournament_groups')->upsert(
                    $payload,
                    ['id'],
                    ['tournament_id', 'name', 'created_at', 'updated_at']
                );
            }

            $count += count($payload);
        }, 'id');

        return $count;
    }

    private function hydrateTournamentUserPlayerMap(): void
    {
        $this->tournamentUserToPlayerId = $this->target()->table('tournament_players')
            ->select(['id', 'tournament_id', 'user_id'])
            ->get()
            ->mapWithKeys(fn ($row) => [$this->tupleKey((int) $row->tournament_id, (int) $row->user_id) => (int) $row->id])
            ->all();
    }

    private function hydrateTournamentPlayerGroupIds(int $chunk, bool $dryRun): int
    {
        $count = 0;

        $this->legacy()->table('event_joiners')->orderBy('id')->chunkById($chunk, function ($rows) use (&$count, $dryRun): void {
            foreach ($rows as $row) {
                $groupId = $this->toPositiveIntOrNull($row->group_id);
                if (! $groupId) {
                    continue;
                }

                if (! $dryRun) {
                    $this->target()->table('tournament_players')
                        ->where('id', (int) $row->id)
                        ->update(['group_id' => $groupId]);
                }

                $count++;
            }
        }, 'id');

        return $count;
    }

    private function upsertTournamentGroupMembers(int $chunk, bool $dryRun): int
    {
        $count = 0;

        $this->legacy()->table('event_group_members')->orderBy('id')->chunkById($chunk, function ($rows) use (&$count, $dryRun): void {
            $payload = [];
            foreach ($rows as $row) {
                $payload[] = [
                    'id' => (int) $row->id,
                    'group_id' => (int) $row->group_id,
                    'player_id' => (int) $row->player_id,
                    'created_at' => $this->toDateTime($row->created_at) ?? now(),
                    'updated_at' => $this->toDateTime($row->updated_at) ?? now(),
                ];
            }

            if (! $dryRun && ! empty($payload)) {
                $this->target()->table('tournament_group_members')->upsert(
                    $payload,
                    ['id'],
                    ['group_id', 'player_id', 'created_at', 'updated_at']
                );
            }

            $count += count($payload);
        }, 'id');

        return $count;
    }

    private function upsertTournamentRounds(int $chunk, bool $dryRun): int
    {
        $count = 0;

        $this->legacy()->table('event_rounds')->orderBy('id')->chunkById($chunk, function ($rows) use (&$count, $dryRun): void {
            $payload = [];
            foreach ($rows as $row) {
                $payload[] = [
                    'id' => (int) $row->id,
                    'tournament_id' => (int) $row->event_id,
                    'round_number' => max(1, (int) ($row->round_number ?? 1)),
                    'group_name' => $this->cleanString($row->group_name),
                    'bracket' => $this->mapBracket($row->bracket),
                    'bracket_type' => $this->cleanString($row->bracket_type),
                    'group_number' => $this->toPositiveIntOrNull($row->group_number),
                    'created_at' => $this->toDateTime($row->created_at) ?? now(),
                    'updated_at' => $this->toDateTime($row->updated_at) ?? now(),
                ];
            }

            if (! $dryRun && ! empty($payload)) {
                $this->target()->table('tournament_rounds')->upsert(
                    $payload,
                    ['id'],
                    ['tournament_id', 'round_number', 'group_name', 'bracket', 'bracket_type', 'group_number', 'created_at', 'updated_at']
                );
            }

            $count += count($payload);
        }, 'id');

        return $count;
    }

    private function upsertTournamentStations(int $chunk, bool $dryRun): int
    {
        $count = 0;

        $this->legacy()->table('event_stations')->orderBy('id')->chunkById($chunk, function ($rows) use (&$count, $dryRun): void {
            $payload = [];
            foreach ($rows as $row) {
                $payload[] = [
                    'id' => (int) $row->id,
                    'tournament_id' => (int) $row->event_id,
                    'name' => $this->cleanString($row->name) ?? 'Station',
                    'is_active' => (bool) ($row->is_active ?? true),
                    'created_at' => $this->toDateTime($row->created_at) ?? now(),
                    'updated_at' => $this->toDateTime($row->updated_at) ?? now(),
                ];
            }

            if (! $dryRun && ! empty($payload)) {
                $this->target()->table('tournament_stations')->upsert(
                    $payload,
                    ['id'],
                    ['tournament_id', 'name', 'is_active', 'created_at', 'updated_at']
                );
            }

            $count += count($payload);
        }, 'id');

        return $count;
    }

    private function upsertTournamentMatches(int $chunk, bool $dryRun): int
    {
        $count = 0;

        $statusMap = [
            'pending' => 'pending',
            'on-going' => 'ongoing',
            'ongoing' => 'ongoing',
            'completed' => 'completed',
        ];

        $this->legacy()->table('event_mathes')->orderBy('id')->chunkById($chunk, function ($rows) use (&$count, $dryRun, $statusMap): void {
            $payload = [];
            foreach ($rows as $row) {
                $tournamentId = $this->toPositiveIntOrNull($row->event_id)
                    ?? $this->resolveRoundTournamentId($this->toPositiveIntOrNull($row->round_id));

                if (! $tournamentId) {
                    continue;
                }

                $participant1 = $this->toPositiveIntOrNull($row->participant1_id) ?? $this->toPositiveIntOrNull($row->player1_id);
                $participant2 = $this->toPositiveIntOrNull($row->participant2_id) ?? $this->toPositiveIntOrNull($row->player2_id);

                $winner = $this->resolveWinnerPlayerId(
                    $tournamentId,
                    $this->toPositiveIntOrNull($row->winner_id),
                    $participant1,
                    $participant2
                );

                $legacyResult = strtolower((string) $row->result);
                $mappedResult = match ($legacyResult) {
                    'p1' => 'p1',
                    'p2' => 'p2',
                    'draw' => 'draw',
                    'bye' => 'bye',
                    default => null,
                };

                $legacyStatus = strtolower((string) ($row->status ?? 'pending'));

                $payload[] = [
                    'id' => (int) $row->id,
                    'tournament_id' => $tournamentId,
                    'round_id' => $this->toPositiveIntOrNull($row->round_id),
                    'station_id' => $this->toPositiveIntOrNull($row->station_id),
                    'participant1_id' => $participant1,
                    'participant2_id' => $participant2,
                    'winner_player_id' => $winner,
                    'result' => $mappedResult,
                    'participant1_score' => $row->participant1_score,
                    'participant2_score' => $row->participant2_score,
                    'next_match_id' => $this->toPositiveIntOrNull($row->next_match_id),
                    'loser_next_match_id' => $this->toPositiveIntOrNull($row->loser_next_match_id),
                    'match_number' => $this->toPositiveIntOrNull($row->match_number),
                    'placement_match_for' => $this->toPositiveIntOrNull($row->placement_match_for),
                    'is_bye' => (bool) ((int) ($row->is_bye ?? 0)),
                    'status' => $statusMap[$legacyStatus] ?? 'pending',
                    'scheduled_at' => $this->toDateTime($row->scheduled),
                    'finished_at' => $this->toDateTime($row->finished),
                    'created_at' => $this->toDateTime($row->created_at) ?? now(),
                    'updated_at' => $this->toDateTime($row->updated_at) ?? now(),
                ];
            }

            if (! $dryRun && ! empty($payload)) {
                $this->target()->table('tournament_matches')->upsert(
                    $payload,
                    ['id'],
                    [
                        'tournament_id', 'round_id', 'station_id', 'participant1_id', 'participant2_id', 'winner_player_id',
                        'result', 'participant1_score', 'participant2_score', 'next_match_id', 'loser_next_match_id',
                        'match_number', 'placement_match_for', 'is_bye', 'status', 'scheduled_at', 'finished_at',
                        'created_at', 'updated_at',
                    ]
                );
            }

            $count += count($payload);
        }, 'id');

        return $count;
    }

    private function upsertTournamentResults(int $chunk, bool $dryRun): int
    {
        $count = 0;

        $this->legacy()->table('event_placements')->orderBy('id')->chunkById($chunk, function ($rows) use (&$count, $dryRun): void {
            $payload = [];
            foreach ($rows as $row) {
                $payload[] = [
                    'id' => (int) $row->id,
                    'tournament_id' => (int) $row->event_id,
                    'participant_id' => (int) $row->participant_id,
                    'placement' => max(1, (int) ($row->placement ?? 1)),
                    'created_at' => $this->toDateTime($row->created_at) ?? now(),
                    'updated_at' => $this->toDateTime($row->updated_at) ?? now(),
                ];
            }

            if (! $dryRun && ! empty($payload)) {
                $this->target()->table('tournament_results')->upsert(
                    $payload,
                    ['id'],
                    ['tournament_id', 'participant_id', 'placement', 'created_at', 'updated_at']
                );
            }

            $count += count($payload);
        }, 'id');

        return $count;
    }

    private function upsertSwissSettings(int $chunk, bool $dryRun): int
    {
        return $this->upsertTournamentSettings(
            legacyTable: 'event_swiss_settings',
            targetTable: 'tournament_swiss_settings',
            chunk: $chunk,
            dryRun: $dryRun,
            mapper: function ($row): array {
                return [
                    'id' => (int) $row->id,
                    'tournament_id' => (int) $row->event_id,
                    'points_match_win' => $row->points_match_win ?? 1.0,
                    'points_match_tie' => $row->points_match_tie ?? 0.5,
                    'points_game_win' => $row->points_game_win ?? 0.0,
                    'points_game_tie' => $row->points_game_tie ?? 0.0,
                    'points_bye' => $row->points_bye ?? 1.0,
                    'total_rounds' => $this->toPositiveIntOrNull($row->total_rounds),
                    'created_at' => $this->toDateTime($row->created_at) ?? now(),
                    'updated_at' => $this->toDateTime($row->updated_at) ?? now(),
                ];
            },
            updates: ['tournament_id', 'points_match_win', 'points_match_tie', 'points_game_win', 'points_game_tie', 'points_bye', 'total_rounds', 'created_at', 'updated_at']
        );
    }

    private function upsertRoundRobinSettings(int $chunk, bool $dryRun): int
    {
        return $this->upsertTournamentSettings(
            legacyTable: 'event_round_robin_settings',
            targetTable: 'tournament_round_robin_settings',
            chunk: $chunk,
            dryRun: $dryRun,
            mapper: function ($row): array {
                return [
                    'id' => (int) $row->id,
                    'tournament_id' => (int) $row->event_id,
                    'rounds_per_opponent' => max(1, (int) ($row->rounds_per_opponent ?? 1)),
                    'ranking_mode' => $this->cleanString($row->ranking_mode) ?? 'match_wins',
                    'points_match_win' => $row->points_match_win ?? 1.0,
                    'points_match_tie' => $row->points_match_tie ?? 0.5,
                    'points_game_win' => $row->points_game_win ?? 0.0,
                    'points_game_tie' => $row->points_game_tie ?? 0.0,
                    'points_bye' => $row->points_bye ?? 1.0,
                    'created_at' => $this->toDateTime($row->created_at) ?? now(),
                    'updated_at' => $this->toDateTime($row->updated_at) ?? now(),
                ];
            },
            updates: [
                'tournament_id', 'rounds_per_opponent', 'ranking_mode', 'points_match_win', 'points_match_tie',
                'points_game_win', 'points_game_tie', 'points_bye', 'created_at', 'updated_at',
            ]
        );
    }

    private function upsertDoubleElimSettings(int $chunk, bool $dryRun): int
    {
        return $this->upsertTournamentSettings(
            legacyTable: 'event_double_elim_settings',
            targetTable: 'tournament_double_elim_settings',
            chunk: $chunk,
            dryRun: $dryRun,
            mapper: function ($row): array {
                return [
                    'id' => (int) $row->id,
                    'tournament_id' => (int) $row->event_id,
                    'split_participants' => (bool) ((int) ($row->split_participants ?? 0)),
                    'grand_finals_mode' => $this->cleanString($row->grand_finals_mode) ?? 'reset',
                    'created_at' => $this->toDateTime($row->created_at) ?? now(),
                    'updated_at' => $this->toDateTime($row->updated_at) ?? now(),
                ];
            },
            updates: ['tournament_id', 'split_participants', 'grand_finals_mode', 'created_at', 'updated_at']
        );
    }

    private function upsertDoubleStageSettings(int $chunk, bool $dryRun): int
    {
        return $this->upsertTournamentSettings(
            legacyTable: 'event_double_stage_settings',
            targetTable: 'tournament_double_stage_settings',
            chunk: $chunk,
            dryRun: $dryRun,
            mapper: function ($row): array {
                return [
                    'id' => (int) $row->id,
                    'tournament_id' => (int) $row->event_id,
                    'group_size' => max(1, (int) ($row->group_size ?? 4)),
                    'advance_per_group' => max(1, (int) ($row->advance_per_group ?? 2)),
                    'group_stage_format_id' => $this->toPositiveIntOrNull($row->group_stage_format_id),
                    'created_at' => $this->toDateTime($row->created_at) ?? now(),
                    'updated_at' => $this->toDateTime($row->updated_at) ?? now(),
                ];
            },
            updates: ['tournament_id', 'group_size', 'advance_per_group', 'group_stage_format_id', 'created_at', 'updated_at']
        );
    }

    /**
     * @param  callable(object): array<string,mixed>  $mapper
     * @param  array<int,string>  $updates
     */
    private function upsertTournamentSettings(string $legacyTable, string $targetTable, int $chunk, bool $dryRun, callable $mapper, array $updates): int
    {
        $count = 0;

        $this->legacy()->table($legacyTable)->orderBy('id')->chunkById($chunk, function ($rows) use (&$count, $dryRun, $mapper, $targetTable, $updates): void {
            $payload = [];
            foreach ($rows as $row) {
                $payload[] = $mapper($row);
            }

            if (! $dryRun && ! empty($payload)) {
                $this->target()->table($targetTable)->upsert($payload, ['id'], $updates);
            }

            $count += count($payload);
        }, 'id');

        return $count;
    }

    private function hydrateTournamentWinnerPlayerIds(int $chunk, bool $dryRun): int
    {
        $count = 0;

        $this->legacy()->table('events')->orderBy('id')->chunkById($chunk, function ($rows) use (&$count, $dryRun): void {
            foreach ($rows as $row) {
                $winnerLegacy = $this->toPositiveIntOrNull($row->winner_id);
                if (! $winnerLegacy) {
                    continue;
                }

                $winnerPlayerId = null;

                $playerById = $this->target()->table('tournament_players')
                    ->where('id', $winnerLegacy)
                    ->where('tournament_id', (int) $row->id)
                    ->value('id');

                if ($playerById) {
                    $winnerPlayerId = (int) $playerById;
                } else {
                    $key = $this->tupleKey((int) $row->id, $winnerLegacy);
                    $winnerPlayerId = Arr::get($this->tournamentUserToPlayerId, $key);
                }

                if (! $winnerPlayerId) {
                    continue;
                }

                if (! $dryRun) {
                    $this->target()->table('tournaments')
                        ->where('id', (int) $row->id)
                        ->update(['winner_player_id' => $winnerPlayerId]);
                }

                $count++;
            }
        }, 'id');

        return $count;
    }

    private function upsertBattles(int $chunk, bool $dryRun): int
    {
        $count = 0;

        $statusMap = [
            'PENDING' => 'pending',
            'ONGOING' => 'ongoing',
            'GAME OVER' => 'game_over',
            'DECLINE' => 'declined',
            'DECISION' => 'finalizing',
            'INVALID' => 'invalid',
            'FINALIZING' => 'finalizing',
            'CANCELLED' => 'cancelled',
            'REPORTED' => 'reported',
        ];

        $this->legacy()->table('battles')->orderBy('id')->chunkById($chunk, function ($rows) use (&$count, $dryRun, $statusMap): void {
            $payload = [];
            foreach ($rows as $row) {
                $payload[] = [
                    'id' => (int) $row->id,
                    'user_id' => (int) $row->user_id,
                    'challenger_id' => (int) $row->challenger_id,
                    'winner_user_id' => $this->toPositiveIntOrNull($row->winner),
                    'loser_user_id' => $this->toPositiveIntOrNull($row->loser),
                    'battle_code' => $this->cleanString($row->battle_code),
                    'status' => $statusMap[strtoupper((string) $row->status)] ?? 'pending',
                    'started_at' => $this->toDateTime($row->start),
                    'ended_at' => $this->toDateTime($row->start_end),
                    'mode' => $this->cleanString($row->type),
                    'score' => $this->toPositiveIntOrNull($row->score),
                    'winner_validated' => (bool) ((int) ($row->validate ?? 0)),
                    'challenger_validated' => (bool) ((int) ($row->challenger_validate ?? 0)),
                    'created_at' => $this->toDateTime($row->created_at) ?? now(),
                    'updated_at' => $this->toDateTime($row->updated_at) ?? now(),
                ];
            }

            if (! $dryRun && ! empty($payload)) {
                $this->target()->table('battles')->upsert(
                    $payload,
                    ['id'],
                    [
                        'user_id', 'challenger_id', 'winner_user_id', 'loser_user_id', 'battle_code', 'status',
                        'started_at', 'ended_at', 'mode', 'score', 'winner_validated',
                        'challenger_validated', 'created_at', 'updated_at',
                    ]
                );
            }

            $count += count($payload);
        }, 'id');

        return $count;
    }

    private function upsertIncidentReportsFromReports(int $chunk, bool $dryRun): int
    {
        $count = 0;

        $this->legacy()->table('reports')->orderBy('id')->chunkById($chunk, function ($rows) use (&$count, $dryRun): void {
            $payload = [];
            foreach ($rows as $row) {
                $payload[] = [
                    'id' => (int) $row->id,
                    'reporter_user_id' => (int) $row->user_id,
                    'reported_user_id' => $this->toPositiveIntOrNull($row->opponent_id),
                    'source_type' => 'battle',
                    'source_id' => $this->toPositiveIntOrNull($row->battle_id),
                    'category' => $this->truncate($this->cleanString($row->reason) ?? 'other', 60),
                    'status' => 'open',
                    'severity' => 'medium',
                    'details' => $this->cleanString($row->comments),
                    'resolved_at' => null,
                    'resolved_by_user_id' => null,
                    'created_at' => $this->toDateTime($row->created_at) ?? now(),
                    'updated_at' => $this->toDateTime($row->updated_at) ?? now(),
                ];
            }

            if (! $dryRun && ! empty($payload)) {
                $this->target()->table('incident_reports')->upsert(
                    $payload,
                    ['id'],
                    [
                        'reporter_user_id', 'reported_user_id', 'source_type', 'source_id', 'category', 'status',
                        'severity', 'details', 'resolved_at', 'resolved_by_user_id', 'created_at', 'updated_at',
                    ]
                );
            }

            $count += count($payload);
        }, 'id');

        return $count;
    }

    private function upsertIncidentReportsFromBattleReports(int $chunk, bool $dryRun): int
    {
        $legacyOffset = (int) $this->legacy()->table('reports')->max('id');
        $defaultReporterId = (int) ($this->target()->table('users')->min('id') ?? 0);

        // In dry-run we do not persist rows, so reporter fallback can be synthetic.
        if ($dryRun && $defaultReporterId <= 0) {
            $defaultReporterId = 1;
        }

        if (! $dryRun && $defaultReporterId <= 0) {
            throw new \RuntimeException('Cannot map battle_reports without at least one user in target users table.');
        }

        $statusMap = [
            'PENDING' => 'open',
            'ACKNOWLEDGE' => 'under_review',
            'REJECT' => 'rejected',
        ];

        $count = 0;

        $this->legacy()->table('battle_reports')->orderBy('id')->chunkById($chunk, function ($rows) use (&$count, $dryRun, $legacyOffset, $defaultReporterId, $statusMap): void {
            $payload = [];

            foreach ($rows as $row) {
                $reporterId = $this->resolveUserIdByEmail($row->email) ?? $this->resolveBattleOwner($row->battle_id) ?? $defaultReporterId;
                $status = $statusMap[strtoupper((string) $row->status)] ?? 'open';

                $detailsParts = array_filter([
                    $this->cleanString($row->description),
                    $this->cleanString($row->picture) ? 'Attachment: '.$this->cleanString($row->picture) : null,
                    $this->cleanString($row->email) ? 'Reporter email: '.$this->cleanString($row->email) : null,
                ]);

                $payload[] = [
                    'id' => $legacyOffset + (int) $row->id,
                    'reporter_user_id' => $reporterId,
                    'reported_user_id' => null,
                    'source_type' => 'battle',
                    'source_id' => $this->toPositiveIntOrNull($row->battle_id),
                    'category' => 'other',
                    'status' => $status,
                    'severity' => 'medium',
                    'details' => implode("\n", $detailsParts),
                    'resolved_at' => in_array($status, ['rejected', 'resolved', 'closed'], true) ? ($this->toDateTime($row->updated_at) ?? now()) : null,
                    'resolved_by_user_id' => null,
                    'created_at' => $this->toDateTime($row->created_at) ?? now(),
                    'updated_at' => $this->toDateTime($row->updated_at) ?? now(),
                ];
            }

            if (! $dryRun && ! empty($payload)) {
                $this->target()->table('incident_reports')->upsert(
                    $payload,
                    ['id'],
                    [
                        'reporter_user_id', 'reported_user_id', 'source_type', 'source_id', 'category', 'status',
                        'severity', 'details', 'resolved_at', 'resolved_by_user_id', 'created_at', 'updated_at',
                    ]
                );
            }

            $count += count($payload);
        }, 'id');

        return $count;
    }

    private function upsertIncidentComments(int $chunk, bool $dryRun): int
    {
        $count = 0;

        $this->legacy()->table('report_comments')->orderBy('id')->chunkById($chunk, function ($rows) use (&$count, $dryRun): void {
            $payload = [];

            foreach ($rows as $row) {
                $payload[] = [
                    'id' => (int) $row->id,
                    'report_id' => (int) $row->report_id,
                    'author_user_id' => (int) $row->user_id,
                    'comment' => $this->cleanString($row->comment) ?? '',
                    'is_internal' => true,
                    'created_at' => $this->toDateTime($row->created_at) ?? now(),
                    'updated_at' => $this->toDateTime($row->updated_at) ?? now(),
                ];
            }

            if (! $dryRun && ! empty($payload)) {
                $this->target()->table('incident_report_comments')->upsert(
                    $payload,
                    ['id'],
                    ['report_id', 'author_user_id', 'comment', 'is_internal', 'created_at', 'updated_at']
                );
            }

            $count += count($payload);
        }, 'id');

        return $count;
    }

    private function seedRankingTypes(bool $dryRun): int
    {
        $types = [
            ['code' => 'duel_ranking', 'name' => 'Duel Ranking', 'source_domain' => 'battle', 'is_active' => true],
            ['code' => 'tournament_ranking', 'name' => 'Tournament Ranking', 'source_domain' => 'tournament', 'is_active' => true],
        ];

        $now = now();
        foreach ($types as &$type) {
            $type['created_at'] = $now;
            $type['updated_at'] = $now;
        }
        unset($type);

        if (! $dryRun) {
            $this->target()->table('ranking_types')->upsert(
                $types,
                ['code'],
                ['name', 'source_domain', 'is_active', 'updated_at']
            );
        }

        return count($types);
    }

    private function ensureDuelRankingGlobalBoard(bool $dryRun): int
    {
        if ($dryRun) {
            return 0;
        }

        $duelRulesetId = (int) $this->target()->table('ranking_types')->where('code', 'duel_ranking')->value('id');
        if (! $duelRulesetId) {
            throw new \RuntimeException('Ranking type duel_ranking not found after seeding.');
        }

        $existing = $this->target()->table('ranking_boards')
            ->where('ruleset_id', $duelRulesetId)
            ->where('scope_level', 'global')
            ->value('id');

        if ($existing) {
            return (int) $existing;
        }

        return (int) $this->target()->table('ranking_boards')->insertGetId([
            'ruleset_id' => $duelRulesetId,
            'scope_level' => 'global',
            'region_id' => null,
            'province_id' => null,
            'city_id' => null,
            'barangay_id' => null,
            'season_key' => null,
            'starts_at' => null,
            'ends_at' => null,
            'is_active' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    private function bootstrapRankingScores(int $boardId, int $chunk, bool $dryRun): int
    {
        if ($dryRun) {
            return (int) $this->legacy()->table('users')->count();
        }

        if ($boardId <= 0) {
            throw new \RuntimeException('Ranking board ID is required for non-dry-run bootstrap.');
        }

        $count = 0;

        $this->legacy()->table('users')->orderBy('id')->chunkById($chunk, function ($rows) use (&$count, $boardId): void {
            $payload = [];
            foreach ($rows as $row) {
                $payload[] = [
                    'leaderboard_id' => $boardId,
                    'user_id' => (int) $row->id,
                    'points' => (float) ($row->scoring_points ?? 0),
                    'wins' => 0,
                    'losses' => 0,
                    'draws' => 0,
                    'matches_played' => 0,
                    'win_streak' => max(0, (int) ($row->win_streak ?? 0)),
                    'rank_position' => $this->toPositiveIntOrNull($row->rank),
                    'last_activity_at' => $this->toDateTime($row->updated_at),
                    'created_at' => $this->toDateTime($row->created_at) ?? now(),
                    'updated_at' => $this->toDateTime($row->updated_at) ?? now(),
                ];
            }

            $this->target()->table('ranking_scores')->upsert(
                $payload,
                ['leaderboard_id', 'user_id'],
                ['points', 'wins', 'losses', 'draws', 'matches_played', 'win_streak', 'rank_position', 'last_activity_at', 'updated_at']
            );

            $count += count($payload);
        }, 'id');

        return $count;
    }

    private function bootstrapRankingHistory(int $boardId, int $chunk, bool $dryRun): int
    {
        if ($dryRun) {
            return (int) $this->legacy()->table('users')->count();
        }

        $count = 0;

        $this->legacy()->table('users')->orderBy('id')->chunkById($chunk, function ($rows) use (&$count, $boardId): void {
            $payload = [];
            foreach ($rows as $row) {
                $userId = (int) $row->id;
                $payload[] = [
                    'leaderboard_id' => $boardId,
                    'user_id' => $userId,
                    'source_type' => 'manual_adjustment',
                    'source_id' => $userId,
                    'points_delta' => (float) ($row->scoring_points ?? 0),
                    'occurred_at' => $this->toDateTime($row->updated_at) ?? now(),
                    'note' => 'Legacy scoring_points baseline',
                    'created_at' => now(),
                    'updated_at' => now(),
                ];
            }

            $this->target()->table('ranking_history')->upsert(
                $payload,
                ['leaderboard_id', 'source_type', 'source_id', 'user_id'],
                ['points_delta', 'occurred_at', 'note', 'updated_at']
            );

            $count += count($payload);
        }, 'id');

        return $count;
    }

    private function recalculateRankingPositions(int $boardId): void
    {
        $rows = $this->target()->table('ranking_scores')
            ->where('leaderboard_id', $boardId)
            ->orderByDesc('points')
            ->orderBy('user_id')
            ->get(['id']);

        $position = 1;
        foreach ($rows as $row) {
            $this->target()->table('ranking_scores')
                ->where('id', (int) $row->id)
                ->update(['rank_position' => $position, 'updated_at' => now()]);

            $position++;
        }
    }

    private function resolveWinnerPlayerId(int $tournamentId, ?int $winnerLegacyId, ?int $participant1Id, ?int $participant2Id): ?int
    {
        if (! $winnerLegacyId) {
            return null;
        }

        if ($participant1Id && $winnerLegacyId === $participant1Id) {
            return $winnerLegacyId;
        }

        if ($participant2Id && $winnerLegacyId === $participant2Id) {
            return $winnerLegacyId;
        }

        $playerExists = $this->target()->table('tournament_players')
            ->where('id', $winnerLegacyId)
            ->where('tournament_id', $tournamentId)
            ->exists();

        if ($playerExists) {
            return $winnerLegacyId;
        }

        $lookupKey = $this->tupleKey($tournamentId, $winnerLegacyId);

        return Arr::get($this->tournamentUserToPlayerId, $lookupKey);
    }

    private function resolveRoundTournamentId(?int $roundId): ?int
    {
        if (! $roundId) {
            return null;
        }

        $eventId = $this->legacy()->table('event_rounds')->where('id', $roundId)->value('event_id');

        return $this->toPositiveIntOrNull($eventId);
    }

    private function resolveLocationId(string $kind, mixed $rawName): ?int
    {
        $name = $this->normalizeLookupKey($rawName);
        if ($name === '') {
            return null;
        }

        return match ($kind) {
            'region' => Arr::get($this->regionNameToId, $name),
            'province' => Arr::get($this->provinceNameToId, $name),
            'city' => Arr::get($this->cityNameToId, $name),
            default => null,
        };
    }

    private function resolveUserIdByEmail(mixed $email): ?int
    {
        $value = $this->cleanString($email);
        if (! $value) {
            return null;
        }

        $id = $this->target()->table('users')->where('email', $value)->value('id');

        return $id ? (int) $id : null;
    }

    private function resolveBattleOwner(mixed $battleId): ?int
    {
        $id = $this->toPositiveIntOrNull($battleId);
        if (! $id) {
            return null;
        }

        $userId = $this->target()->table('battles')->where('id', $id)->value('user_id');

        return $userId ? (int) $userId : null;
    }

    private function printSummary(): void
    {
        if (empty($this->stepStats)) {
            return;
        }

        $this->newLine();
        $this->info('Phase 2 summary:');

        foreach ($this->stepStats as $step => $stats) {
            $this->line($step.':');
            foreach ($stats as $key => $value) {
                if (is_array($value)) {
                    $this->line('  - '.$key.': '.json_encode($value));
                    continue;
                }

                $this->line('  - '.$key.': '.$value);
            }
        }
    }

    private function cleanString(mixed $value): ?string
    {
        if (! is_string($value)) {
            return null;
        }

        $trimmed = trim($value);

        return $trimmed === '' ? null : $trimmed;
    }

    private function normalizeLookupKey(mixed $value): string
    {
        if (! is_string($value)) {
            return '';
        }

        $trimmed = trim($value);
        if ($trimmed === '') {
            return '';
        }

        $singleSpaced = preg_replace('/\s+/', ' ', $trimmed) ?: $trimmed;

        return mb_strtolower($singleSpaced);
    }

    private function toDateTime(mixed $value): ?string
    {
        if (! is_string($value) || trim($value) === '') {
            return null;
        }

        try {
            return Carbon::parse($value)->toDateTimeString();
        } catch (\Throwable) {
            return null;
        }
    }

    private function toDate(mixed $value): ?string
    {
        if (! is_string($value) || trim($value) === '') {
            return null;
        }

        try {
            return Carbon::parse($value)->toDateString();
        } catch (\Throwable) {
            return null;
        }
    }

    private function toPositiveIntOrNull(mixed $value): ?int
    {
        if ($value === null || $value === '') {
            return null;
        }

        $intValue = (int) $value;

        return $intValue > 0 ? $intValue : null;
    }

    private function mapBracket(mixed $value): ?string
    {
        $normalized = strtoupper((string) $value);

        return match ($normalized) {
            'UPPER' => 'upper',
            'LOWER' => 'lower',
            default => null,
        };
    }

    private function truncate(string $value, int $limit): string
    {
        return mb_strlen($value) > $limit ? mb_substr($value, 0, $limit) : $value;
    }

    private function tupleKey(int $a, int $b): string
    {
        return $a.'::'.$b;
    }

    private function legacy(): ConnectionInterface
    {
        return DB::connection($this->legacyConnection);
    }

    private function target(): ConnectionInterface
    {
        return DB::connection(config('database.default'));
    }
}
