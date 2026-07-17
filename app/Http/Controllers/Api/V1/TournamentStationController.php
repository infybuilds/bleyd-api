<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Concerns\AuthorizesTournamentManagement;
use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\StoreTournamentStationRequest;
use App\Http\Requests\Api\V1\UpdateTournamentStationRequest;
use App\Http\Resources\Api\V1\TournamentStationResource;
use App\Models\Tournament;
use App\Models\TournamentStation;
use App\Services\Tournament\AutoAssignTournamentStationsService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Http\Response;

class TournamentStationController extends Controller
{
    use AuthorizesTournamentManagement;

    public function __construct(
        private readonly AutoAssignTournamentStationsService $autoAssignTournamentStationsService,
    ) {}

    public function index(Request $request, Tournament $tournament): AnonymousResourceCollection
    {
        $query = TournamentStation::query()->where('tournament_id', $tournament->id);

        if (! is_null($request->query('is_active'))) {
            $isActive = filter_var($request->query('is_active'), FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);
            if ($isActive !== null) {
                $query->where('is_active', $isActive);
            }
        }

        $perPage = max(1, min((int) $request->integer('per_page', 20), 100));

        $stations = $query
            ->orderBy('id')
            ->paginate($perPage)
            ->appends($request->query());

        return TournamentStationResource::collection($stations);
    }

    public function store(StoreTournamentStationRequest $request, Tournament $tournament): JsonResponse
    {
        $this->authorizeTournamentManagement($request, $tournament, 'tournament.station_create');

        $station = TournamentStation::query()->create([
            'tournament_id' => $tournament->id,
            ...$request->validated(),
        ]);

        $station->refresh();

        $this->autoAssignTournamentStationsService->handle($tournament, [(int) $station->id]);

        return (new TournamentStationResource($station))
            ->response()
            ->setStatusCode(Response::HTTP_CREATED);
    }

    public function show(Tournament $tournament, TournamentStation $station): TournamentStationResource
    {
        $station = $this->resolveStation($tournament, $station);

        return new TournamentStationResource($station);
    }

    public function update(
        UpdateTournamentStationRequest $request,
        Tournament $tournament,
        TournamentStation $station
    ): TournamentStationResource {
        $this->authorizeTournamentManagement($request, $tournament, 'tournament.station_update', [
            'station_id' => (int) $station->id,
        ]);

        $station = $this->resolveStation($tournament, $station);
        $station->fill($request->validated());
        $station->save();

        return new TournamentStationResource($station);
    }

    public function destroy(Request $request, Tournament $tournament, TournamentStation $station): Response
    {
        $this->authorizeTournamentManagement($request, $tournament, 'tournament.station_delete', [
            'station_id' => (int) $station->id,
        ]);

        $station = $this->resolveStation($tournament, $station);
        $station->delete();

        return response()->noContent();
    }

    private function resolveStation(Tournament $tournament, TournamentStation $station): TournamentStation
    {
        abort_if((int) $station->tournament_id !== (int) $tournament->id, Response::HTTP_NOT_FOUND);

        return $station;
    }
}
