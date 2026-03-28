<?php

namespace App\Services\Auth;

use App\Models\PlayerProfile;
use App\Models\User;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\QueryException;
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
        try {
            $accountProfile = $this->playerProfileSyncService->ensureAccountProfileFor($user);
        } catch (QueryException $exception) {
            if (! $this->isMissingChildProfilesTableException($exception)) {
                throw $exception;
            }

            return $this->buildFallbackAccountProfile($user);
        }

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
            ->with(['region', 'province', 'city', 'childProfile.activePendingAccountUpgrade'])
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
        try {
            $this->playerProfileSyncService->ensureAccountProfileFor($user);
            $this->playerProfileSyncService->syncManagedChildrenFor($user);

            return PlayerProfile::query()
                ->with(['region', 'province', 'city', 'childProfile.activePendingAccountUpgrade'])
                ->where('owner_user_id', $user->id)
                ->orderByRaw("case when kind = 'account' then 0 else 1 end")
                ->orderBy('created_at')
                ->get();
        } catch (QueryException $exception) {
            if (! $this->isMissingChildProfilesTableException($exception)) {
                throw $exception;
            }

            return new Collection([$this->buildFallbackAccountProfile($user)]);
        }
    }

    private function buildFallbackAccountProfile(User $user): PlayerProfile
    {
        $user->loadMissing(['address.region', 'address.province', 'address.city']);
        $address = $user->address;

        $profile = new PlayerProfile([
            'id' => (int) $user->id,
            'owner_user_id' => (int) $user->id,
            'user_id' => (int) $user->id,
            'child_profile_id' => null,
            'kind' => 'account',
            'blader_name' => (string) $user->blader_name,
            'first_name' => (string) $user->first_name,
            'last_name' => (string) $user->last_name,
            'gender' => (string) $user->gender,
            'birthday' => $user->birthday?->toDateString(),
            'region_id' => $address?->region_id,
            'province_id' => $address?->province_id,
            'city_id' => $address?->city_id,
            'profile_image_path' => $user->profile_image_path,
        ]);

        $profile->setRelation('region', $address?->region);
        $profile->setRelation('province', $address?->province);
        $profile->setRelation('city', $address?->city);

        return $profile;
    }

    private function isMissingChildProfilesTableException(QueryException $exception): bool
    {
        $message = $exception->getMessage();

        return str_contains($message, 'child_profiles')
            && (
                str_contains($message, '42S02')
                || str_contains($message, 'Base table or view not found')
                || str_contains($message, 'no such table')
            );
    }
}
