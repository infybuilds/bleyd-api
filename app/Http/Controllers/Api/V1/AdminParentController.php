<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\IndexAdminParentsRequest;
use App\Http\Resources\Api\V1\AdminParentResource;
use App\Models\User;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;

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
            ->with('childProfiles')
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
        $parent->load('childProfiles');

        return new AdminParentResource($parent);
    }
}
