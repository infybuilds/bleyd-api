<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\IndexAdminParentsRequest;
use App\Http\Resources\Api\V1\AdminParentResource;
use App\Models\User;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Http\Response;
use Illuminate\Validation\ValidationException;

class AdminParentController extends Controller
{
    /**
     * Directory of all parent accounts with a summary of their children (PRD-09).
     */
    public function index(IndexAdminParentsRequest $request): AnonymousResourceCollection
    {
        $filters = $request->validated();
        $perPage = max(1, min((int) ($filters['per_page'] ?? 25), 100));

        $query = User::query()
            ->role('parent')
            ->with(['childProfiles', 'approvedParentAccessRequest'])
            ->withCount('childProfiles')
            ->orderByDesc('id');

        if (isset($filters['search'])) {
            $search = trim((string) $filters['search']);
            if ($search !== '') {
                $query->where(function ($inner) use ($search): void {
                    $inner
                        ->where('blader_name', 'like', "%{$search}%")
                        ->orWhere('email', 'like', "%{$search}%");
                });
            }
        }

        $parents = $query->paginate($perPage)->appends($request->query());

        return AdminParentResource::collection($parents);
    }

    public function show(User $parent): AdminParentResource
    {
        $parent->load(['childProfiles', 'approvedParentAccessRequest']);

        return new AdminParentResource($parent);
    }

    /**
     * PRD-09 "remove parent": revoke ONLY the parent role, reverting the user to whatever other
     * roles they held (e.g. player, organizer). Blocked while non-graduated children remain, so
     * children are never orphaned — the admin must remove or migrate each child first. If the
     * user is left with no roles, they fall back to a plain player.
     */
    public function destroy(User $parent): AdminParentResource
    {
        abort_if(! $parent->hasRole('parent'), Response::HTTP_NOT_FOUND, 'This account is not a parent.');

        $remainingChildren = $parent->childProfiles()->whereNull('graduated_at')->count();
        if ($remainingChildren > 0) {
            throw ValidationException::withMessages([
                'parent' => ['Remove or migrate this parent\'s '.$remainingChildren.' child profile(s) before removing the parent role.'],
            ]);
        }

        $parent->removeRole('parent');
        if ($parent->roles()->count() === 0) {
            $parent->assignRole('player');
        }

        return new AdminParentResource($parent->fresh(['childProfiles', 'roles']));
    }
}
