<?php

namespace App\Services\Tournament;

use App\Models\Tournament;
use App\Models\TournamentMatch;
use App\Models\TournamentStation;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;

class AutoAssignTournamentStationsService
{
    /**
     * @param  list<int>  $stationIds
     * @return EloquentCollection<int, TournamentMatch>
     */
    public function handle(Tournament $tournament, array $stationIds = []): EloquentCollection
    {
        if (! $tournament->auto_assign_stations) {
            return new EloquentCollection;
        }

        $occupiedStationIds = TournamentMatch::query()
            ->where('tournament_id', $tournament->id)
            ->whereNotNull('station_id')
            ->whereIn('status', ['pending', 'ongoing'])
            ->pluck('station_id')
            ->filter()
            ->map(static fn (mixed $id): int => (int) $id)
            ->all();

        $availableStations = TournamentStation::query()
            ->where('tournament_id', $tournament->id)
            ->where('is_active', true)
            ->when($stationIds !== [], function ($query) use ($stationIds): void {
                $query->whereIn('id', $stationIds);
            })
            ->when($occupiedStationIds !== [], function ($query) use ($occupiedStationIds): void {
                $query->whereNotIn('id', $occupiedStationIds);
            })
            ->orderBy('id')
            ->get();

        if ($availableStations->isEmpty()) {
            return new EloquentCollection;
        }

        $unassignedMatches = TournamentMatch::query()
            ->where('tournament_id', $tournament->id)
            ->whereNull('station_id')
            ->where('status', 'pending')
            ->where('is_bye', false)
            ->whereNotNull('participant1_id')
            ->whereNotNull('participant2_id')
            ->orderBy('round_id')
            ->orderBy('match_number')
            ->orderBy('id')
            ->limit($availableStations->count())
            ->get();

        if ($unassignedMatches->isEmpty()) {
            return new EloquentCollection;
        }

        foreach ($unassignedMatches as $index => $match) {
            $station = $availableStations->get($index);
            if (! $station) {
                break;
            }

            $match->station_id = (int) $station->id;
            $match->save();
            $match->setRelation('station', $station);
        }

        return $unassignedMatches;
    }
}
