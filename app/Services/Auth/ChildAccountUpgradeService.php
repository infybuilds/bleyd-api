<?php

namespace App\Services\Auth;

use App\Models\ChildAccountUpgrade;
use App\Models\ChildProfile;
use App\Models\PlayerProfile;
use App\Models\User;
use App\Models\UserAddress;
use App\Notifications\ChildAccountUpgradeClaimNotification;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Spatie\Permission\Models\Role;

class ChildAccountUpgradeService
{
    private const CLAIM_TTL_DAYS = 2;

    public function __construct(
        private readonly PlayerProfileSyncService $playerProfileSyncService
    ) {}

    public function initiateForParent(User $parent, ChildProfile $childProfile, string $email): ChildAccountUpgrade
    {
        $scopedChildProfile = $this->scopedChildProfile($parent, $childProfile);

        return $this->createPendingClaim($scopedChildProfile, $email, (int) $parent->id);
    }

    /**
     * PRD-09: admin-initiated migration of a child into a standalone player account. Reuses the
     * same claim-link flow as the parent-initiated path, but scoped to any child (not the actor's
     * own). The claim is recorded against the child's real parent for continuity.
     */
    public function initiateForAdmin(ChildProfile $childProfile, string $email): ChildAccountUpgrade
    {
        $childProfile->loadMissing('activePendingAccountUpgrade');
        abort_if($childProfile->graduated_at !== null, 410, 'This child profile has already been upgraded.');

        return $this->createPendingClaim($childProfile, $email, (int) $childProfile->parent_user_id);
    }

    private function createPendingClaim(ChildProfile $childProfile, string $email, int $parentUserId): ChildAccountUpgrade
    {
        $normalizedEmail = strtolower(trim($email));

        $this->expireStalePendingClaimsForChild($childProfile->id);
        $this->expireStalePendingClaimsForEmail($normalizedEmail);
        $this->ensureEligibleForUpgrade($childProfile);
        $this->ensureNoPendingClaimForChild($childProfile);
        $this->ensureEmailIsAvailableForClaim($normalizedEmail);

        $token = Str::random(64);
        $upgrade = ChildAccountUpgrade::query()->create([
            'child_profile_id' => $childProfile->id,
            'parent_user_id' => $parentUserId,
            'email' => $normalizedEmail,
            'token_hash' => $this->hashToken($token),
            'status' => ChildAccountUpgrade::STATUS_PENDING,
            'expires_at' => now()->addDays(self::CLAIM_TTL_DAYS),
        ])->fresh(['childProfile']);

        Notification::route('mail', $normalizedEmail)->notify(
            new ChildAccountUpgradeClaimNotification(
                (string) $childProfile->blader_name,
                $token,
                $upgrade->expires_at ?? now()->addDays(self::CLAIM_TTL_DAYS),
            ),
        );

        return $upgrade;
    }

    public function resolveClaim(string $token): ChildAccountUpgrade
    {
        $upgrade = $this->findUpgradeByToken($token);
        $this->assertClaimIsAvailable($upgrade, true);

        return $upgrade->load('childProfile');
    }

    public function completeClaim(string $token, string $password): ChildAccountUpgrade
    {
        return DB::transaction(function () use ($token, $password): ChildAccountUpgrade {
            $upgrade = ChildAccountUpgrade::query()
                ->where('token_hash', $this->hashToken($token))
                ->lockForUpdate()
                ->first();

            abort_if(! $upgrade, 404, 'This child account upgrade link is invalid.');

            $this->assertClaimIsAvailable($upgrade, true);

            $childProfile = ChildProfile::query()
                ->with(['region', 'province', 'city'])
                ->lockForUpdate()
                ->find($upgrade->child_profile_id);

            abort_if(! $childProfile, 404, 'This child profile is no longer available for upgrade.');

            if ($childProfile->isGraduated()) {
                abort(410, 'This child profile has already been upgraded.');
            }

            $normalizedEmail = strtolower(trim((string) $upgrade->email));
            if (User::query()->where('email', $normalizedEmail)->exists()) {
                throw ValidationException::withMessages([
                    'email' => ['This email is already registered.'],
                ]);
            }

            $playerRole = Role::findOrCreate('player', 'sanctum');

            $user = new User([
                'first_name' => (string) $childProfile->first_name,
                'last_name' => (string) $childProfile->last_name,
                'gender' => (string) $childProfile->gender,
                'birthday' => $childProfile->birthday?->toDateString(),
                'blader_name' => (string) $childProfile->blader_name,
                'profile_image_path' => $childProfile->profile_image_path,
                'email' => $normalizedEmail,
                'password' => $password,
            ]);
            $user->email_verified_at = now();
            $user->save();
            $user->assignRole($playerRole);

            if ($childProfile->region_id || $childProfile->province_id || $childProfile->city_id) {
                UserAddress::query()->updateOrCreate(
                    ['user_id' => $user->id],
                    [
                        'region_id' => $childProfile->region_id,
                        'province_id' => $childProfile->province_id,
                        'city_id' => $childProfile->city_id,
                    ],
                );
            }

            $playerProfile = PlayerProfile::query()
                ->where('child_profile_id', $childProfile->id)
                ->lockForUpdate()
                ->first();

            if (! $playerProfile instanceof PlayerProfile) {
                $playerProfile = $this->playerProfileSyncService->syncChildProfile($childProfile);
                $playerProfile = PlayerProfile::query()
                    ->whereKey($playerProfile->id)
                    ->lockForUpdate()
                    ->first();
            }

            abort_if(! $playerProfile instanceof PlayerProfile, 409, 'Unable to transfer this child profile history.');

            $playerProfile->forceFill([
                'owner_user_id' => $user->id,
                'user_id' => $user->id,
                'child_profile_id' => null,
                'kind' => 'account',
            ])->save();

            $childProfile->forceFill([
                'graduated_to_user_id' => $user->id,
                'graduated_at' => now(),
            ])->save();

            $upgrade->forceFill([
                'status' => ChildAccountUpgrade::STATUS_COMPLETED,
                'completed_at' => now(),
            ])->save();

            $this->playerProfileSyncService->ensureAccountProfileFor($user->fresh(['address']));

            return $upgrade->fresh(['childProfile']);
        });
    }

    private function scopedChildProfile(User $parent, ChildProfile $childProfile): ChildProfile
    {
        if ((int) $childProfile->parent_user_id !== (int) $parent->id || $childProfile->graduated_at !== null) {
            abort(404);
        }

        return $childProfile->loadMissing('activePendingAccountUpgrade');
    }

    private function ensureEligibleForUpgrade(ChildProfile $childProfile): void
    {
        if (! $childProfile->isEligibleForAccountUpgrade()) {
            throw ValidationException::withMessages([
                'child' => ['Only child profiles that are already 18 can upgrade to a full account.'],
            ]);
        }
    }

    private function ensureNoPendingClaimForChild(ChildProfile $childProfile): void
    {
        if ($childProfile->activePendingAccountUpgrade()->exists()) {
            throw ValidationException::withMessages([
                'child' => ['This child profile already has a pending account upgrade claim.'],
            ]);
        }
    }

    private function ensureEmailIsAvailableForClaim(string $email): void
    {
        if (User::query()->where('email', $email)->exists()) {
            throw ValidationException::withMessages([
                'email' => ['This email is already registered.'],
            ]);
        }

        $hasPendingEmailClaim = ChildAccountUpgrade::query()
            ->where('status', ChildAccountUpgrade::STATUS_PENDING)
            ->where('email', $email)
            ->where('expires_at', '>', now())
            ->exists();

        if ($hasPendingEmailClaim) {
            throw ValidationException::withMessages([
                'email' => ['This email already has a pending child account upgrade claim.'],
            ]);
        }
    }

    private function findUpgradeByToken(string $token): ChildAccountUpgrade
    {
        $upgrade = ChildAccountUpgrade::query()
            ->where('token_hash', $this->hashToken($token))
            ->first();

        abort_if(! $upgrade, 404, 'This child account upgrade link is invalid.');

        return $upgrade;
    }

    private function assertClaimIsAvailable(ChildAccountUpgrade $upgrade, bool $expireIfStale): void
    {
        if ($upgrade->status === ChildAccountUpgrade::STATUS_COMPLETED) {
            abort(410, 'This child account upgrade link has already been used.');
        }

        if ($upgrade->status !== ChildAccountUpgrade::STATUS_PENDING) {
            abort(410, 'This child account upgrade link is no longer available.');
        }

        if ($upgrade->isExpired()) {
            if ($expireIfStale) {
                $upgrade->forceFill([
                    'status' => ChildAccountUpgrade::STATUS_EXPIRED,
                ])->save();
            }

            abort(410, 'This child account upgrade link has expired.');
        }
    }

    private function expireStalePendingClaimsForChild(int $childProfileId): void
    {
        ChildAccountUpgrade::query()
            ->where('child_profile_id', $childProfileId)
            ->where('status', ChildAccountUpgrade::STATUS_PENDING)
            ->where('expires_at', '<=', now())
            ->update([
                'status' => ChildAccountUpgrade::STATUS_EXPIRED,
            ]);
    }

    private function expireStalePendingClaimsForEmail(string $email): void
    {
        ChildAccountUpgrade::query()
            ->where('email', $email)
            ->where('status', ChildAccountUpgrade::STATUS_PENDING)
            ->where('expires_at', '<=', now())
            ->update([
                'status' => ChildAccountUpgrade::STATUS_EXPIRED,
            ]);
    }

    private function hashToken(string $token): string
    {
        return hash('sha256', trim($token));
    }
}
