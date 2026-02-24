<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\UpsertTournamentRegistrationRequest;
use App\Http\Resources\Api\V1\TournamentRegistrationResource;
use App\Models\Tournament;
use App\Models\TournamentRegistration;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

class TournamentRegistrationController extends Controller
{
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
        $this->ensureOrganizer($request, $tournament);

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

    private function ensureOrganizer(Request $request, Tournament $tournament): void
    {
        $user = $request->user();

        abort_if(! $user, Response::HTTP_UNAUTHORIZED);
        abort_if((int) $user->id !== (int) $tournament->organizer_user_id, Response::HTTP_FORBIDDEN);
    }
}
