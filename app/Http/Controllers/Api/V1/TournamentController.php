<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Concerns\AuthorizesTournamentManagement;
use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\StoreTournamentRequest;
use App\Http\Requests\Api\V1\UpdateTournamentRequest;
use App\Http\Resources\Api\V1\TournamentResource;
use App\Models\Tournament;
use App\Models\TournamentFormat;
use App\Models\TournamentPlayer;
use App\Models\TournamentType;
use App\Models\User;
use App\Services\Auth\ActivePlayerProfileResolver;
use App\Services\Tournament\CreateTournamentService;
use App\Services\Tournament\DeleteTournamentService;
use App\Services\Tournament\ListTournamentsService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Http\Response;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Storage;

class TournamentController extends Controller
{
    use AuthorizesTournamentManagement;

    public function __construct(
        private readonly ActivePlayerProfileResolver $activePlayerProfileResolver,
        private readonly ListTournamentsService $listTournamentsService,
        private readonly CreateTournamentService $createTournamentService,
        private readonly DeleteTournamentService $deleteTournamentService,
    ) {}

    public function index(Request $request): AnonymousResourceCollection
    {
        $tournaments = $this->listTournamentsService->handle($request);

        $this->attachViewerPlayerContext($request, $tournaments->items());

        return TournamentResource::collection($tournaments);
    }

    public function store(StoreTournamentRequest $request): JsonResponse
    {
        $user = $request->user();
        abort_if(! $user, Response::HTTP_UNAUTHORIZED);
        $this->ensureCanCreateTournament($user);

        $payload = $request->validated();
        $bannerUpload = $request->file('banner');
        unset($payload['banner']);
        $tournament = $this->createTournamentService->handle($payload, $bannerUpload, $user);
        $tournament->load([
            'organizerUser',
            'category',
            'type',
            'format',
            'registration',
            'swissSettings',
            'doubleStageSettings.groupStageFormat',
            'city',
        ]);
        $tournament->loadCount('players');
        $this->forgetPublicHomeFeed();

        return (new TournamentResource($tournament))
            ->response()
            ->setStatusCode(Response::HTTP_CREATED);
    }

    public function show(Tournament $tournament): TournamentResource
    {
        $tournament->load([
            'organizerUser',
            'category',
            'type',
            'format',
            'registration',
            'swissSettings',
            'doubleStageSettings.groupStageFormat',
            'city',
        ]);
        $tournament->loadCount('players');
        $this->attachViewerPlayerContext(request(), [$tournament]);

        return new TournamentResource($tournament);
    }

    public function update(UpdateTournamentRequest $request, Tournament $tournament): TournamentResource
    {
        $this->authorizeTournamentManagement($request, $tournament, 'tournament.update');

        $payload = $request->validated();
        $bannerUpload = $request->file('banner');
        $removeBanner = $request->boolean('remove_banner');
        $existingBannerPath = $tournament->banner_path;
        unset($payload['banner'], $payload['remove_banner']);
        $payload = $this->resolveTypeAndFormatIds($payload);

        if ($bannerUpload instanceof UploadedFile) {
            $payload['banner_path'] = $this->storeTournamentBanner($bannerUpload, (int) $tournament->id);
            $removeBanner = false;
        }

        if ($removeBanner) {
            $payload['banner_path'] = null;
        }

        $tournament->fill($payload);
        $tournament->save();

        if (
            $existingBannerPath
            && $existingBannerPath !== $tournament->banner_path
        ) {
            Storage::disk('public')->delete($existingBannerPath);
        }

        $tournament->load([
            'organizerUser',
            'category',
            'type',
            'format',
            'registration',
            'swissSettings',
            'doubleStageSettings.groupStageFormat',
            'city',
        ]);
        $tournament->loadCount('players');
        $this->forgetPublicHomeFeed();

        return new TournamentResource($tournament);
    }

    public function destroy(Request $request, Tournament $tournament): Response
    {
        $user = $request->user();
        abort_if(! $user, Response::HTTP_UNAUTHORIZED);

        // A child profile of an organizer must be treated as a normal player and
        // cannot manage (delete) the parent's tournaments (PRD-44).
        abort_if(
            $this->activePlayerProfileResolver->resolveForRequest($request)->kind === 'child',
            Response::HTTP_FORBIDDEN,
            'Child profiles cannot manage tournaments.'
        );

        $this->deleteTournamentService->handle($user, $tournament);
        $this->forgetPublicHomeFeed();

        return response()->noContent();
    }

    private function ensureCanCreateTournament(User $user): void
    {
        if ($user->hasAnyRole(['admin', 'moderator'])) {
            abort(Response::HTTP_FORBIDDEN, 'This role cannot create tournaments.');
        }

        abort_if(! $user->hasRole('organizer'), Response::HTTP_FORBIDDEN, 'Only organizers can create tournaments.');
        $this->ensureActiveOrganizerGrant($user);
    }

    private function ensureActiveOrganizerGrant(User $user): void
    {
        $grant = $user->organizerGrant()->first();
        $today = now()->startOfDay();

        if (
            ! $grant
            || $grant->status !== 'active'
            || ! $grant->valid_until
            || $grant->valid_until->lt($today)
        ) {
            abort(Response::HTTP_FORBIDDEN, 'Organizer status is inactive or expired. Please re-apply as organizer.');
        }
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    private function resolveTypeAndFormatIds(array $payload): array
    {
        $typeName = $this->normalizeDictionaryName($payload['type_name'] ?? null);
        $formatName = $this->normalizeDictionaryName($payload['format_name'] ?? null);
        $groupFormatName = $this->normalizeDictionaryName($payload['double_stage_group_format_name'] ?? null);

        unset($payload['type_name'], $payload['format_name'], $payload['double_stage_group_format_name']);

        if (! isset($payload['type_id']) && $typeName !== null) {
            $type = TournamentType::query()->firstOrCreate(['name' => $typeName]);
            $payload['type_id'] = (int) $type->id;
        }

        if (! isset($payload['format_id']) && $formatName !== null) {
            $format = TournamentFormat::query()->firstOrCreate(['name' => $formatName]);
            $payload['format_id'] = (int) $format->id;
        }

        if (! isset($payload['double_stage_group_format_id']) && $groupFormatName !== null) {
            $groupStageFormat = TournamentFormat::query()->firstOrCreate(['name' => $groupFormatName]);
            $payload['double_stage_group_format_id'] = (int) $groupStageFormat->id;
        }

        return $payload;
    }

    private function normalizeDictionaryName(mixed $value): ?string
    {
        if (! is_string($value)) {
            return null;
        }

        $normalized = strtolower(trim($value));
        $normalized = str_replace(['-', ' '], '_', $normalized);
        $normalized = preg_replace('/_+/', '_', $normalized);

        if (! is_string($normalized) || $normalized === '') {
            return null;
        }

        return $normalized;
    }

    private function storeTournamentBanner(UploadedFile $file, int $tournamentId): string
    {
        return $file->store("tournament-banners/{$tournamentId}", 'public');
    }

    private function forgetPublicHomeFeed(): void
    {
        Cache::forget('public_home_feed:v3');
    }

    /**
     * @param  array<int, Tournament>  $tournaments
     */
    private function attachViewerPlayerContext(Request $request, array $tournaments): void
    {
        if ($tournaments === []) {
            return;
        }

        $viewer = $request->user('sanctum') ?? $request->user();
        if (! $viewer) {
            return;
        }

        $tournamentIds = array_values(array_map(
            static fn (Tournament $tournament): int => (int) $tournament->id,
            $tournaments
        ));

        $activeProfile = $this->activePlayerProfileResolver->resolveForRequest($request);

        $viewerPlayersByTournament = TournamentPlayer::query()
            ->where('player_profile_id', (int) $activeProfile->id)
            ->whereIn('tournament_id', $tournamentIds)
            ->get()
            ->keyBy('tournament_id');

        foreach ($tournaments as $tournament) {
            $tournament->setRelation('viewerPlayer', $viewerPlayersByTournament->get((int) $tournament->id));
        }
    }
}
