<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\IndexAdminUsersRequest;
use App\Http\Requests\Api\V1\UpdateAdminUserRestrictionRequest;
use App\Http\Resources\Api\V1\AdminUserResource;
use App\Http\Resources\Api\V1\AdminUserRestrictionResource;
use App\Models\User;
use App\Services\Admin\AdminUserSuspensionService;
use Illuminate\Contracts\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;

class AdminUserController extends Controller
{
    public function __construct(private readonly AdminUserSuspensionService $suspensionService) {}

    public function index(IndexAdminUsersRequest $request): AnonymousResourceCollection
    {
        $filters = $request->validated();
        $perPage = max(1, min((int) ($filters['per_page'] ?? 25), 100));

        $query = User::query()->with('roles');

        if (isset($filters['search'])) {
            $searchTerm = trim((string) $filters['search']);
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
        }

        if (isset($filters['role'])) {
            $query->role((string) $filters['role'], 'sanctum');
        }

        if (array_key_exists('suspended', $filters)) {
            $this->applySuspendedFilter($query, (bool) $filters['suspended']);
        }

        $sortBy = $filters['sort_by'] ?? 'created_at';
        $sortDir = $filters['sort_dir'] ?? ($sortBy === 'created_at' ? 'desc' : 'asc');
        $query->orderBy($sortBy, $sortDir)->orderBy('id', 'asc');

        $users = $query->paginate($perPage)->appends($request->query());

        return AdminUserResource::collection($users);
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
