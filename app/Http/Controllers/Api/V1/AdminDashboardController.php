<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\IndexAdminOrganizerGrantsRequest;
use App\Http\Resources\Api\V1\AdminOrganizerGrantResource;
use App\Http\Resources\Api\V1\AdminOverviewResource;
use App\Models\ChildProfile;
use App\Models\OrganizerGrant;
use App\Models\Tournament;
use App\Models\TournamentRequest;
use App\Models\User;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;

class AdminDashboardController extends Controller
{
    public function overview(): AdminOverviewResource
    {
        $today = now()->toDateString();

        return new AdminOverviewResource([
            // PRD-33: children are real accounts — count non-graduated ones alongside full users
            // (graduated children already appear as their new User, so they are not double-counted).
            'users_total' => User::query()->count()
                + ChildProfile::query()->whereNull('graduated_to_user_id')->count(),
            'tournaments_total' => Tournament::query()->count(),
            'organizer_requests_pending' => TournamentRequest::query()
                ->where('status', 'for_verification')
                ->count(),
            'organizer_grants_active' => OrganizerGrant::query()
                ->where('status', 'active')
                ->whereDate('valid_until', '>=', $today)
                ->count(),
        ]);
    }

    public function organizerGrants(
        IndexAdminOrganizerGrantsRequest $request
    ): AnonymousResourceCollection {
        $filters = $request->validated();
        $perPage = max(1, min((int) ($filters['per_page'] ?? 25), 100));

        $query = OrganizerGrant::query()
            ->with(['user', 'sourceRequest'])
            ->orderByDesc('last_renewed_at')
            ->orderByDesc('id');

        if (isset($filters['status'])) {
            $query->where('status', (string) $filters['status']);
        }

        $activeOnly = (bool) ($filters['active_only'] ?? false);
        if ($activeOnly) {
            $query
                ->where('status', 'active')
                ->whereDate('valid_until', '>=', now()->toDateString());
        }

        if (isset($filters['search'])) {
            $searchTerm = trim((string) $filters['search']);
            if ($searchTerm !== '') {
                $query->whereHas('user', function ($userQuery) use ($searchTerm): void {
                    $userQuery
                        ->where('blader_name', 'like', "%{$searchTerm}%")
                        ->orWhere('email', 'like', "%{$searchTerm}%");
                });
            }
        }

        $grants = $query
            ->paginate($perPage)
            ->appends($request->query());

        return AdminOrganizerGrantResource::collection($grants);
    }
}
