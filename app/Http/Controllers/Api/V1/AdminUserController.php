<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\IndexAdminUsersRequest;
use App\Http\Requests\Api\V1\UpdateAdminUserRestrictionRequest;
use App\Http\Resources\Api\V1\AdminDirectoryResource;
use App\Http\Resources\Api\V1\AdminUserRestrictionResource;
use App\Models\ChildProfile;
use App\Models\User;
use App\Services\Admin\AdminUserSuspensionService;
use Illuminate\Contracts\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Facades\DB;

class AdminUserController extends Controller
{
    public function __construct(private readonly AdminUserSuspensionService $suspensionService) {}

    public function index(IndexAdminUsersRequest $request): AnonymousResourceCollection
    {
        $filters = $request->validated();
        $perPage = max(1, min((int) ($filters['per_page'] ?? 25), 100));
        $searchTerm = isset($filters['search']) ? trim((string) $filters['search']) : '';

        $query = User::query();
        if ($searchTerm !== '') {
            $query->where(function (Builder $searchQuery) use ($searchTerm): void {
                $searchQuery
                    ->where('blader_name', 'like', "%{$searchTerm}%")
                    ->orWhere('email', 'like', "%{$searchTerm}%");

                if (ctype_digit($searchTerm)) {
                    $searchQuery->orWhere('id', (int) $searchTerm);
                }
            });
        }

        if (isset($filters['role'])) {
            $query->role((string) $filters['role'], 'sanctum');
        }

        if (array_key_exists('suspended', $filters)) {
            $this->applySuspendedFilter($query, (bool) $filters['suspended']);
        }

        $usersSelect = $query->selectRaw(
            "users.id, users.blader_name, users.email, users.created_at, 'user' as account_type, CAST(NULL AS UNSIGNED) as parent_user_id"
        );

        // PRD-33: non-graduated children join the directory as first-class rows, EXCEPT when a
        // role filter (children have no role) or the suspended filter (children can't be suspended)
        // is active — those are user-only concepts.
        $includeChildren = ! isset($filters['role']) && ($filters['suspended'] ?? false) !== true;

        if ($includeChildren) {
            $childrenSelect = ChildProfile::query()
                ->whereNull('graduated_to_user_id')
                ->when($searchTerm !== '', function (Builder $childQuery) use ($searchTerm): void {
                    $childQuery->where(function (Builder $inner) use ($searchTerm): void {
                        $inner->where('blader_name', 'like', "%{$searchTerm}%");
                        if (ctype_digit($searchTerm)) {
                            $inner->orWhere('id', (int) $searchTerm);
                        }
                    });
                })
                ->selectRaw(
                    "child_profiles.id, child_profiles.blader_name, CAST(NULL AS CHAR) as email, child_profiles.created_at, 'child' as account_type, child_profiles.parent_user_id"
                );

            $usersSelect = $usersSelect->unionAll($childrenSelect);
        }

        $sortBy = $filters['sort_by'] ?? 'created_at';
        $sortDir = $filters['sort_dir'] ?? ($sortBy === 'created_at' ? 'desc' : 'asc');

        $paginator = DB::query()
            ->fromSub($usersSelect, 'directory')
            ->orderBy($sortBy, $sortDir)
            ->orderBy('id', 'asc')
            ->paginate($perPage)
            ->appends($request->query());

        $this->enrichDirectoryRows($paginator->getCollection());

        return AdminDirectoryResource::collection($paginator);
    }

    /**
     * Batch-attach roles/suspension (users) and the parent reference (children) onto the page's
     * union rows so AdminDirectoryResource renders without N+1.
     *
     * @param  \Illuminate\Support\Collection<int, object>  $rows
     */
    private function enrichDirectoryRows($rows): void
    {
        $userIds = $rows->where('account_type', 'user')->pluck('id')->all();
        $parentIds = $rows->where('account_type', 'child')->pluck('parent_user_id')->filter()->unique()->all();

        $users = User::query()->with('roles')->whereIn('id', $userIds)->get()->keyBy('id');
        $parents = User::query()->whereIn('id', $parentIds)->get(['id', 'blader_name'])->keyBy('id');

        foreach ($rows as $row) {
            if ($row->account_type === 'user') {
                $user = $users->get($row->id);
                $isSuspended = (bool) $user?->isSuspended();
                $row->_roles = $user ? $user->getRoleNames()->values()->all() : [];
                $row->_is_suspended = $isSuspended;
                $row->_suspended_at = $isSuspended ? $user->suspended_at : null;
                $row->_suspension_ends_at = $isSuspended ? $user->suspension_ends_at : null;
                $row->_suspension_reason = $isSuspended ? $user->suspension_reason : null;
                $row->_parent = null;

                continue;
            }

            $parent = $parents->get($row->parent_user_id);
            $row->_roles = [];
            $row->_is_suspended = false;
            $row->_suspended_at = null;
            $row->_suspension_ends_at = null;
            $row->_suspension_reason = null;
            $row->_parent = $parent ? ['id' => (int) $parent->id, 'blader_name' => $parent->blader_name] : null;
        }
    }

    private function applySuspendedFilter(Builder $query, bool $suspended): void
    {
        if ($suspended) {
            $query
                ->whereNotNull('suspended_at')
                ->where(function (Builder $inner): void {
                    $inner
                        ->whereNull('suspension_ends_at')
                        ->orWhere('suspension_ends_at', '>', now());
                });

            return;
        }

        $query->where(function (Builder $inner): void {
            $inner
                ->whereNull('suspended_at')
                ->orWhere('suspension_ends_at', '<=', now());
        });
    }

    public function suspend(
        UpdateAdminUserRestrictionRequest $request,
        User $user
    ): AdminUserRestrictionResource {
        $validated = $request->validated();

        $updated = $this->suspensionService->suspend(
            $request->user(),
            $user,
            (string) $validated['duration'],
            $validated['reason'] ?? null
        );

        return (new AdminUserRestrictionResource($updated))
            ->additional(['message' => 'Account restricted.']);
    }

    public function unsuspend(Request $request, User $user): AdminUserRestrictionResource
    {
        $updated = $this->suspensionService->unsuspend($request->user(), $user);

        return (new AdminUserRestrictionResource($updated))
            ->additional(['message' => 'Account restriction lifted.']);
    }
}
