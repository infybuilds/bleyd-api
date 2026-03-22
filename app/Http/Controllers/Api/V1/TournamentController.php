<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\StoreTournamentRequest;
use App\Http\Requests\Api\V1\UpdateTournamentRequest;
use App\Http\Resources\Api\V1\TournamentResource;
use App\Models\OrganizerGrant;
use App\Models\Tournament;
use App\Models\TournamentFormat;
use App\Models\TournamentPlayer;
use App\Models\TournamentType;
use App\Models\User;
use App\Services\Auth\ActivePlayerProfileResolver;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

class TournamentController extends Controller
{
    public function __construct(
        private readonly ActivePlayerProfileResolver $activePlayerProfileResolver
    ) {}

    public function index(Request $request): AnonymousResourceCollection
    {
        $query = Tournament::query()
            ->with(['organizerUser', 'category', 'type', 'format', 'registration', 'city'])
            ->withCount('players');

        if ($status = $request->string('status')->toString()) {
            $query->where('status', $status);
        }

        if ($organizerId = $request->integer('organizer_user_id')) {
            $query->where('organizer_user_id', $organizerId);
        }

        if ($categoryId = $request->integer('category_id')) {
            $query->where('category_id', $categoryId);
        }

        if ($typeId = $request->integer('type_id')) {
            $query->where('type_id', $typeId);
        }

        if ($formatId = $request->integer('format_id')) {
            $query->where('format_id', $formatId);
        }

        if ($search = trim($request->string('search')->toString())) {
            $query->where(function ($builder) use ($search): void {
                $builder->where('title', 'like', "%{$search}%")
                    ->orWhere('summary', 'like', "%{$search}%");
            });
        }

        $allowedSortBy = ['created_at', 'starts_at', 'title'];
        $sortBy = in_array($request->string('sort_by')->toString(), $allowedSortBy, true)
            ? $request->string('sort_by')->toString()
            : 'created_at';

        $sortDir = $request->string('sort_dir')->lower()->toString() === 'asc' ? 'asc' : 'desc';

        $perPage = (int) $request->integer('per_page', 15);
        $perPage = max(1, min($perPage, 100));

        $tournaments = $query->orderBy($sortBy, $sortDir)->paginate($perPage)->appends($request->query());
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
        $payload = $this->resolveTypeAndFormatIds($payload);
        $payload['organizer_user_id'] = (int) $user->id;

        /** @var Tournament $tournament */
        $tournament = DB::transaction(function () use ($payload, $bannerUpload, $user): Tournament {
            $created = Tournament::query()->create($payload);

            if ($bannerUpload instanceof UploadedFile) {
                $created->banner_path = $this->storeTournamentBanner($bannerUpload, (int) $created->id);
                $created->save();
            }

            $this->renewOrganizerGrant($user);

            return $created;
        });
        $tournament->load(['organizerUser', 'category', 'type', 'format']);
        $tournament->loadCount('players');

        return (new TournamentResource($tournament))
            ->response()
            ->setStatusCode(Response::HTTP_CREATED);
    }

    public function show(Tournament $tournament): TournamentResource
    {
        $tournament->load(['organizerUser', 'category', 'type', 'format', 'registration']);
        $tournament->loadCount('players');
        $this->attachViewerPlayerContext(request(), [$tournament]);

        return new TournamentResource($tournament);
    }

    public function update(UpdateTournamentRequest $request, Tournament $tournament): TournamentResource
    {
        $this->ensureOrganizerOwner($request, $tournament);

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

        $tournament->load(['organizerUser', 'category', 'type', 'format']);
        $tournament->loadCount('players');

        return new TournamentResource($tournament);
    }

    public function destroy(Request $request, Tournament $tournament): Response
    {
        $user = $request->user();
        abort_if(! $user, Response::HTTP_UNAUTHORIZED);
        $this->ensureCanCreateTournament($user);
        abort_if((int) $user->id !== (int) $tournament->organizer_user_id, Response::HTTP_FORBIDDEN);

        $tournament->delete();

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

    private function ensureOrganizerOwner(Request $request, Tournament $tournament): void
    {
        $user = $request->user();
        abort_if(! $user, Response::HTTP_UNAUTHORIZED);

        $this->ensureCanCreateTournament($user);
        abort_if((int) $user->id !== (int) $tournament->organizer_user_id, Response::HTTP_FORBIDDEN);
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

    private function renewOrganizerGrant(User $user): void
    {
        /** @var OrganizerGrant|null $grant */
        $grant = OrganizerGrant::query()
            ->where('user_id', (int) $user->id)
            ->lockForUpdate()
            ->first();

        if (! $grant) {
            abort(Response::HTTP_FORBIDDEN, 'Organizer status is inactive or expired. Please re-apply as organizer.');
        }

        $grant->status = 'active';
        $grant->valid_until = now()->addDays(365)->toDateString();
        $grant->last_renewed_at = now();
        $grant->save();
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    private function resolveTypeAndFormatIds(array $payload): array
    {
        $typeName = $this->normalizeDictionaryName($payload['type_name'] ?? null);
        $formatName = $this->normalizeDictionaryName($payload['format_name'] ?? null);

        unset($payload['type_name'], $payload['format_name']);

        if (! isset($payload['type_id']) && $typeName !== null) {
            $type = TournamentType::query()->firstOrCreate(['name' => $typeName]);
            $payload['type_id'] = (int) $type->id;
        }

        if (! isset($payload['format_id']) && $formatName !== null) {
            $format = TournamentFormat::query()->firstOrCreate(['name' => $formatName]);
            $payload['format_id'] = (int) $format->id;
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
