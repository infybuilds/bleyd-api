<?php

namespace App\Services\Tournament;

use App\Models\Tournament;
use App\Models\User;
use App\Services\Auth\ActivePlayerProfileResolver;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;

class ListTournamentsService
{
    private const DEFAULT_SCOPE = 'upcoming';

    /**
     * @var array<int, string>
     */
    private const ALLOWED_SCOPES = [
        'upcoming',
        'ongoing',
        'joined',
        'joined_history',
        'your',
        'organizer_history',
    ];

    /**
     * @var array<int, string>
     */
    private const AUTH_REQUIRED_SCOPES = [
        'joined',
        'joined_history',
        'your',
        'organizer_history',
    ];

    /**
     * @var array<int, string>
     */
    private const HISTORICAL_STATUSES = [
        'completed',
        'cancelled',
    ];

    /**
     * @var array<int, string>
     */
    private const UPCOMING_EXCLUDED_STATUSES = [
        'ongoing',
        'completed',
        'cancelled',
    ];

    public function __construct(
        private readonly ActivePlayerProfileResolver $activePlayerProfileResolver
    ) {}

    public function handle(Request $request): LengthAwarePaginator
    {
        $query = Tournament::query()
            ->with(['organizerUser', 'category', 'type', 'format', 'registration', 'city'])
            ->withCount('players');

        $scope = $this->resolveRequestedScope($request);

        if ($scope !== null) {
            $this->applyScopeFilter($request, $query, $scope);
        } elseif ($status = $request->string('status')->toString()) {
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

        // Location filters (PRD-48) — narrow to a region / province / city so
        // players can focus on tournaments they can actually attend.
        if ($regionId = $request->integer('region_id')) {
            $query->where('region_id', $regionId);
        }

        if ($provinceId = $request->integer('province_id')) {
            $query->where('province_id', $provinceId);
        }

        if ($cityId = $request->integer('city_id')) {
            $query->where('city_id', $cityId);
        }

        if ($search = trim($request->string('search')->toString())) {
            $query->where(function (Builder $builder) use ($search): void {
                $builder->where('title', 'like', "%{$search}%")
                    ->orWhere('summary', 'like', "%{$search}%");
            });
        }

        $allowedSortBy = ['created_at', 'starts_at', 'title'];
        $sortBy = in_array($request->string('sort_by')->toString(), $allowedSortBy, true)
            ? $request->string('sort_by')->toString()
            : 'created_at';

        $sortDir = $request->string('sort_dir')->lower()->toString() === 'asc' ? 'asc' : 'desc';

        $perPage = (int) $request->integer('per_page', 10);
        $perPage = max(1, min($perPage, 100));
        $requestedPage = max(1, (int) $request->integer('page', 1));

        $tournaments = (clone $query)
            ->orderBy($sortBy, $sortDir)
            ->paginate($perPage, ['*'], 'page', $requestedPage)
            ->appends($request->except('page'));

        if (
            $tournaments->isEmpty()
            && $tournaments->lastPage() > 0
            && $requestedPage > $tournaments->lastPage()
        ) {
            $tournaments = (clone $query)
                ->orderBy($sortBy, $sortDir)
                ->paginate($perPage, ['*'], 'page', $tournaments->lastPage())
                ->appends($request->except('page'));
        }

        return $tournaments;
    }

    private function resolveRequestedScope(Request $request): ?string
    {
        $rawScope = trim($request->string('scope')->toString());
        if ($rawScope !== '') {
            $normalizedScope = strtolower(str_replace('-', '_', $rawScope));

            return in_array($normalizedScope, self::ALLOWED_SCOPES, true)
                ? $normalizedScope
                : self::DEFAULT_SCOPE;
        }

        if (trim($request->string('status')->toString()) !== '') {
            return null;
        }

        return self::DEFAULT_SCOPE;
    }

    private function applyScopeFilter(Request $request, Builder $query, string $scope): void
    {
        $viewer = $request->user('sanctum') ?? $request->user();

        if (in_array($scope, self::AUTH_REQUIRED_SCOPES, true) && ! $viewer instanceof User) {
            $this->forceEmptyResults($query);

            return;
        }

        $now = now();

        switch ($scope) {
            case 'upcoming':
                $query
                    ->whereNotIn('status', self::UPCOMING_EXCLUDED_STATUSES)
                    ->where(function (Builder $builder) use ($now): void {
                        $builder
                            ->whereNull('starts_at')
                            ->orWhere('starts_at', '>=', $now);
                    });
                break;

            case 'ongoing':
                $query->where(function (Builder $builder) use ($now): void {
                    $builder
                        ->where('status', 'ongoing')
                        ->orWhere(function (Builder $startedBuilder) use ($now): void {
                            $startedBuilder
                                ->whereNotIn('status', self::HISTORICAL_STATUSES)
                                ->whereNotNull('starts_at')
                                ->where('starts_at', '<=', $now);
                        });
                });
                break;

            case 'joined':
                $activeProfile = $this->activePlayerProfileResolver->resolveForRequest($request);
                $query
                    ->whereHas('players', function (Builder $builder) use ($activeProfile): void {
                        $builder->where('player_profile_id', (int) $activeProfile->id);
                    })
                    ->whereNotIn('status', self::HISTORICAL_STATUSES);
                break;

            case 'joined_history':
                $activeProfile = $this->activePlayerProfileResolver->resolveForRequest($request);
                $query
                    ->whereHas('players', function (Builder $builder) use ($activeProfile): void {
                        $builder->where('player_profile_id', (int) $activeProfile->id);
                    })
                    ->whereIn('status', self::HISTORICAL_STATUSES);
                break;

            case 'your':
                $query
                    ->where('organizer_user_id', (int) $viewer->id)
                    ->whereNotIn('status', self::HISTORICAL_STATUSES);
                break;

            case 'organizer_history':
                $query
                    ->where('organizer_user_id', (int) $viewer->id)
                    ->whereIn('status', self::HISTORICAL_STATUSES);
                break;
        }
    }

    private function forceEmptyResults(Builder $query): void
    {
        $query->whereRaw('1 = 0');
    }
}
