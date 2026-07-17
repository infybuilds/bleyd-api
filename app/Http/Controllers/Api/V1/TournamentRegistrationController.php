<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Concerns\AuthorizesTournamentManagement;
use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\UpsertTournamentRegistrationRequest;
use App\Http\Resources\Api\V1\TournamentRegistrationResource;
use App\Models\Tournament;
use App\Models\TournamentRegistration;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Response;

class TournamentRegistrationController extends Controller
{
    use AuthorizesTournamentManagement;

    public function show(Tournament $tournament): TournamentRegistrationResource
    {
        $registration = TournamentRegistration::query()
            ->where('tournament_id', $tournament->id)
            ->firstOrFail();

        return new TournamentRegistrationResource($registration);
    }

    public function upsert(
        UpsertTournamentRegistrationRequest $request,
        Tournament $tournament
    ): JsonResponse {
        $this->authorizeTournamentManagement($request, $tournament, 'tournament.registration_update');

        $registration = TournamentRegistration::query()->firstOrNew([
            'tournament_id' => $tournament->id,
        ]);

        $isNew = ! $registration->exists;

        $registration->fill($request->validated());
        $registration->tournament_id = $tournament->id;
        $registration->save();

        return (new TournamentRegistrationResource($registration))
            ->response()
            ->setStatusCode($isNew ? Response::HTTP_CREATED : Response::HTTP_OK);
    }
}
