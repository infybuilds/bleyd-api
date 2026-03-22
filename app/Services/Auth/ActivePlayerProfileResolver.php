<?php

namespace App\Services\Auth;

use App\Models\PlayerProfile;
use App\Models\User;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

class ActivePlayerProfileResolver
{
    public const HEADER_NAME = 'X-Active-Player-Profile';

    public function __construct(
        private readonly PlayerProfileSyncService $playerProfileSyncService
    ) {}

    public function resolveForRequest(Request $request): PlayerProfile
    {
        $user = $request->user('sanctum') ?? $request->user();
        abort_if(! $user instanceof User, Response::HTTP_UNAUTHORIZED);

        return $this->resolveForUser($user, $request->header(self::HEADER_NAME));
    }

    public function resolveForUser(User $user, mixed $requestedProfileId = null): PlayerProfile
    {
        $accountProfile = $this->playerProfileSyncService->ensureAccountProfileFor($user);

        if ($requestedProfileId === null || $requestedProfileId === '') {
            return $accountProfile;
        }

        if (! is_numeric($requestedProfileId) || (int) $requestedProfileId <= 0) {
            abort(Response::HTTP_UNPROCESSABLE_ENTITY, 'Selected player profile id is invalid.');
        }

        if ((int) $requestedProfileId === (int) $accountProfile->id) {
            return $accountProfile;
        }

        $this->playerProfileSyncService->syncManagedChildrenFor($user);

        $selected = PlayerProfile::query()
            ->with(['region', 'province', 'city'])
            ->where('owner_user_id', $user->id)
            ->whereKey((int) $requestedProfileId)
            ->first();

        abort_if(! $selected, Response::HTTP_FORBIDDEN, 'Selected player profile is not available for this account.');

        return $selected;
    }

    /**
     * @return Collection<int, PlayerProfile>
     */
    public function listForUser(User $user): Collection
    {
        $this->playerProfileSyncService->ensureAccountProfileFor($user);
        $this->playerProfileSyncService->syncManagedChildrenFor($user);

        return PlayerProfile::query()
            ->with(['region', 'province', 'city'])
            ->where('owner_user_id', $user->id)
            ->orderByRaw("case when kind = 'account' then 0 else 1 end")
            ->orderBy('created_at')
            ->get();
    }
}
