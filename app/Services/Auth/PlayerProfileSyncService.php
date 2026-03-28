<?php

namespace App\Services\Auth;

use App\Models\ChildProfile;
use App\Models\PlayerProfile;
use App\Models\User;
use App\Models\UserAddress;
use Illuminate\Database\Eloquent\Collection;
use InvalidArgumentException;

class PlayerProfileSyncService
{
    public function ensureAccountProfileFor(User $user): PlayerProfile
    {
        $user->loadMissing('address');

        /** @var UserAddress|null $address */
        $address = $user->address;

        return PlayerProfile::query()->updateOrCreate(
            ['user_id' => $user->id],
            [
                'owner_user_id' => $user->id,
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
            ]
        )->fresh(['region', 'province', 'city']);
    }

    /**
     * @return Collection<int, PlayerProfile>
     */
    public function syncManagedChildrenFor(User $user): Collection
    {
        $children = $user->childProfiles()
            ->whereNull('graduated_at')
            ->get();

        return $children->map(function (ChildProfile $childProfile): PlayerProfile {
            return $this->syncChildProfile($childProfile);
        });
    }

    public function syncChildProfile(ChildProfile $childProfile): PlayerProfile
    {
        if ($childProfile->graduated_at !== null || $childProfile->graduated_to_user_id !== null) {
            $existingAccountProfile = $childProfile->graduated_to_user_id
                ? PlayerProfile::query()
                    ->with(['region', 'province', 'city'])
                    ->where('user_id', $childProfile->graduated_to_user_id)
                    ->first()
                : null;

            if ($existingAccountProfile instanceof PlayerProfile) {
                return $existingAccountProfile;
            }

            throw new InvalidArgumentException('Cannot sync a graduated child profile.');
        }

        return PlayerProfile::query()->updateOrCreate(
            ['child_profile_id' => $childProfile->id],
            [
                'owner_user_id' => $childProfile->parent_user_id,
                'user_id' => null,
                'kind' => 'child',
                'blader_name' => (string) $childProfile->blader_name,
                'first_name' => (string) $childProfile->first_name,
                'last_name' => (string) $childProfile->last_name,
                'gender' => (string) $childProfile->gender,
                'birthday' => $childProfile->birthday?->toDateString(),
                'region_id' => $childProfile->region_id,
                'province_id' => $childProfile->province_id,
                'city_id' => $childProfile->city_id,
                'profile_image_path' => $childProfile->profile_image_path,
            ]
        )->fresh(['region', 'province', 'city']);
    }

    public function deleteChildProfile(ChildProfile $childProfile): void
    {
        PlayerProfile::query()
            ->where('child_profile_id', $childProfile->id)
            ->delete();
    }
}
