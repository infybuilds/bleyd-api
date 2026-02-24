<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

class LegacyPhLocationsSeeder extends Seeder
{
    public function run(): void
    {
        $sqlPath = $this->resolveLegacySqlPath();

        if ($sqlPath === null) {
            $this->command?->error(
                'Legacy SQL dump not found. Expected either BLEYD_LEGACY_SQL_PATH '
                . 'or a local file in this repo: '
                . database_path('seeders/data/legacy_ph_locations.sql')
            );

            return;
        }

        $sql = file_get_contents($sqlPath);

        if ($sql === false || trim($sql) === '') {
            $this->command?->error("Legacy SQL dump is empty or unreadable: {$sqlPath}");

            return;
        }

        $regions = $this->extractMappedRows($sql, 'regions', fn (array $row): array => [
            'id' => (int) $row['id'],
            'psgc_code' => $this->nullableString($row['psgc_code'] ?? null),
            'name' => $this->nullableString($row['description'] ?? null) ?? 'Unknown Region',
            'country_code' => $this->nullableString($row['country_code'] ?? null) ?? 'PH',
            'is_active' => $this->toBool($row['is_enable'] ?? 0),
            'created_at' => $this->nullableString($row['created_at'] ?? null),
            'updated_at' => $this->nullableString($row['updated_at'] ?? null),
        ]);

        $provinces = $this->extractMappedRows($sql, 'provinces', fn (array $row): array => [
            'id' => (int) $row['id'],
            'region_id' => $this->nullableInt($row['region_id'] ?? null),
            'psgc_code' => $this->nullableString($row['psgc_code'] ?? null),
            'name' => $this->nullableString($row['description'] ?? null) ?? 'Unknown Province',
            'is_active' => $this->toBool($row['is_enable'] ?? 0),
            'created_at' => $this->nullableString($row['created_at'] ?? null),
            'updated_at' => $this->nullableString($row['updated_at'] ?? null),
        ]);

        $cities = $this->extractMappedRows($sql, 'cities', fn (array $row): array => [
            'id' => (int) $row['id'],
            'region_id' => $this->nullableInt($row['region_id'] ?? null),
            'province_id' => $this->nullableInt($row['province_id'] ?? null),
            'psgc_code' => $this->nullableString($row['psgc_code'] ?? null),
            'name' => $this->nullableString($row['city_name'] ?? null) ?? 'Unknown City',
            'is_active' => $this->toBool($row['is_enable'] ?? 0),
            'created_at' => $this->nullableString($row['created_at'] ?? null),
            'updated_at' => $this->nullableString($row['updated_at'] ?? null),
        ]);

        if ($regions === [] || $provinces === [] || $cities === []) {
            $this->command?->error('Failed to parse one or more location tables from the legacy SQL dump.');

            return;
        }

        DB::statement('SET FOREIGN_KEY_CHECKS=0');

        try {
            DB::table('cities')->truncate();
            DB::table('provinces')->truncate();
            DB::table('regions')->truncate();

            $this->insertInChunks('regions', $regions);
            $this->insertInChunks('provinces', $provinces);
            $this->insertInChunks('cities', $cities, 1000);
        } finally {
            DB::statement('SET FOREIGN_KEY_CHECKS=1');
        }

        $this->command?->info("Imported legacy PH locations from: {$sqlPath}");
        $this->command?->line('Regions: ' . count($regions));
        $this->command?->line('Provinces: ' . count($provinces));
        $this->command?->line('Cities: ' . count($cities));
    }

    private function resolveLegacySqlPath(): ?string
    {
        $candidates = array_filter([
            env('BLEYD_LEGACY_SQL_PATH'),
            database_path('seeders/data/legacy_ph_locations.sql'),
            database_path('u633068197_bleyd_db.sql'),
        ]);

        foreach ($candidates as $candidate) {
            $real = realpath((string) $candidate);

            if ($real !== false && is_file($real)) {
                return $real;
            }
        }

        return null;
    }

    /**
     * @param  callable(array<string, mixed>): array<string, mixed>  $mapper
     * @return array<int, array<string, mixed>>
     */
    private function extractMappedRows(string $sql, string $table, callable $mapper): array
    {
        $records = [];

        foreach ($this->extractInsertStatements($sql, $table) as $statement) {
            foreach ($this->parseInsertStatement($statement, $table) as $row) {
                $records[] = $mapper($row);
            }
        }

        return $records;
    }

    /**
     * @return array<int, string>
     */
    private function extractInsertStatements(string $sql, string $table): array
    {
        $pattern = '/INSERT INTO `'
            . preg_quote($table, '/')
            . '`\\s*\\(.*?\\)\\s*VALUES\\s*.*?;\\s*/s';

        preg_match_all($pattern, $sql, $matches);

        return $matches[0] ?? [];
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function parseInsertStatement(string $statement, string $table): array
    {
        $pattern = '/INSERT INTO `'
            . preg_quote($table, '/')
            . '`\\s*\\((?<columns>.*?)\\)\\s*VALUES\\s*(?<values>.*);\\s*$/s';

        if (! preg_match($pattern, $statement, $matches)) {
            return [];
        }

        preg_match_all('/`([^`]+)`/', $matches['columns'], $columnMatches);
        $columns = $columnMatches[1] ?? [];

        if ($columns === []) {
            return [];
        }

        $rows = [];

        foreach ($this->extractTupleStrings($matches['values']) as $tupleString) {
            $values = $this->parseTupleValues($tupleString);

            if (count($values) !== count($columns)) {
                continue;
            }

            /** @var array<string, mixed> $row */
            $row = array_combine($columns, $values);
            $rows[] = $row;
        }

        return $rows;
    }

    /**
     * @return array<int, string>
     */
    private function extractTupleStrings(string $valuesPart): array
    {
        $tuples = [];
        $buffer = '';
        $depth = 0;
        $inString = false;
        $escaped = false;
        $length = strlen($valuesPart);

        for ($i = 0; $i < $length; $i++) {
            $char = $valuesPart[$i];

            if ($inString) {
                $buffer .= $char;

                if ($escaped) {
                    $escaped = false;
                    continue;
                }

                if ($char === '\\') {
                    $escaped = true;
                    continue;
                }

                if ($char === "'") {
                    $inString = false;
                }

                continue;
            }

            if ($char === "'") {
                $inString = true;
                $buffer .= $char;
                continue;
            }

            if ($char === '(') {
                $depth++;

                if ($depth === 1) {
                    $buffer = '';
                    continue;
                }
            }

            if ($char === ')') {
                if ($depth === 1) {
                    $tuples[] = $buffer;
                    $buffer = '';
                    $depth--;
                    continue;
                }

                if ($depth > 1) {
                    $depth--;
                }
            }

            if ($depth >= 1) {
                $buffer .= $char;
            }
        }

        return $tuples;
    }

    /**
     * @return array<int, mixed>
     */
    private function parseTupleValues(string $tuple): array
    {
        $values = [];
        $buffer = '';
        $inString = false;
        $escaped = false;
        $length = strlen($tuple);

        for ($i = 0; $i < $length; $i++) {
            $char = $tuple[$i];

            if ($inString) {
                $buffer .= $char;

                if ($escaped) {
                    $escaped = false;
                    continue;
                }

                if ($char === '\\') {
                    $escaped = true;
                    continue;
                }

                if ($char === "'") {
                    $inString = false;
                }

                continue;
            }

            if ($char === "'") {
                $inString = true;
                $buffer .= $char;
                continue;
            }

            if ($char === ',') {
                $values[] = $this->convertSqlToken($buffer);
                $buffer = '';
                continue;
            }

            $buffer .= $char;
        }

        if ($buffer !== '' || str_ends_with($tuple, ',')) {
            $values[] = $this->convertSqlToken($buffer);
        }

        return $values;
    }

    private function convertSqlToken(string $token): mixed
    {
        $trimmed = trim($token);

        if ($trimmed === '' || strtoupper($trimmed) === 'NULL') {
            return null;
        }

        if (str_starts_with($trimmed, "'") && str_ends_with($trimmed, "'")) {
            $value = substr($trimmed, 1, -1);
            $value = str_replace("''", "'", $value);

            return stripcslashes($value);
        }

        if (preg_match('/^-?\\d+$/', $trimmed) === 1) {
            return (int) $trimmed;
        }

        if (is_numeric($trimmed)) {
            return (float) $trimmed;
        }

        return $trimmed;
    }

    /**
     * @param  array<int, array<string, mixed>>  $rows
     */
    private function insertInChunks(string $table, array $rows, int $chunkSize = 500): void
    {
        foreach (array_chunk($rows, $chunkSize) as $chunk) {
            DB::table($table)->insert($chunk);
        }
    }

    private function nullableString(mixed $value): ?string
    {
        if ($value === null) {
            return null;
        }

        $string = trim((string) $value);

        return $string === '' ? null : $string;
    }

    private function nullableInt(mixed $value): ?int
    {
        if ($value === null || $value === '') {
            return null;
        }

        return (int) $value;
    }

    private function toBool(mixed $value): bool
    {
        return (int) $value === 1;
    }
}
