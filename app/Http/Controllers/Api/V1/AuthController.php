<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\ForgotPasswordRequest;
use App\Http\Requests\Api\V1\LoginRequest;
use App\Http\Requests\Api\V1\RegisterRequest;
use App\Http\Requests\Api\V1\ResetPasswordRequest;
use App\Http\Requests\Api\V1\ResendVerificationRequest;
use App\Http\Requests\Api\V1\UpdateProfileRequest;
use App\Http\Resources\Api\V1\PlayerProfileResource;
use App\Models\ChildProfile;
use App\Models\PlayerProfile;
use App\Models\RankingScore;
use App\Models\User;
use App\Models\UserAddress;
use App\Services\Auth\ActivePlayerProfileResolver;
use App\Services\Auth\PlayerProfileSyncService;
use App\Services\Auth\UserCapabilitiesService;
use Illuminate\Auth\Events\PasswordReset;
use Illuminate\Auth\Events\Verified;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Spatie\Permission\Models\Role;

class AuthController extends Controller
{
    public function __construct(
        private readonly UserCapabilitiesService $userCapabilitiesService,
        private readonly PlayerProfileSyncService $playerProfileSyncService,
        private readonly ActivePlayerProfileResolver $activePlayerProfileResolver,
    ) {}

    public function register(RegisterRequest $request): JsonResponse
    {
        $payload = $request->validated();
        $location = $request->resolvedLocation();

        $user = DB::transaction(function () use ($payload, $location, $request): User {
            $user = User::query()->create([
                'first_name' => trim((string) $payload['first_name']),
                'last_name' => trim((string) $payload['last_name']),
                'gender' => $payload['gender'],
                'birthday' => $payload['birthday'],
                'blader_name' => $payload['blader_name'],
                'email' => $payload['email'],
                'password' => $payload['password'],
            ]);

            UserAddress::query()->create([
                'user_id' => $user->id,
                'region_id' => $location['region_id'],
                'province_id' => $location['province_id'],
                'city_id' => $location['city_id'],
            ]);

            if ($request->hasFile('profile_image')) {
                $user->profile_image_path = $request
                    ->file('profile_image')
                    ?->store("profile-images/{$user->id}", 'public');
                $user->save();
            }

            $playerRole = Role::findOrCreate('player', 'sanctum');
            $user->assignRole($playerRole);

            return $user;
        });

        $user->load(['address.region', 'address.province', 'address.city']);
        $this->playerProfileSyncService->ensureAccountProfileFor($user);
        $user->sendEmailVerificationNotification();

        return response()->json([
            'message' => 'Registration successful. Please verify your email before login.',
            ...$this->serializeProfileResponse($user, $this->playerProfileSyncService->ensureAccountProfileFor($user)),
        ], 201);
    }

    public function login(LoginRequest $request): JsonResponse
    {
        $payload = $request->validated();
        $login = $payload['login'];

        $user = User::query()
            ->where(function ($query) use ($login): void {
                $query->where('email', $login)->orWhere('blader_name', $login);
            })
            ->first();

        if (! $user || ! Hash::check($payload['password'], $user->password)) {
            throw ValidationException::withMessages([
                'login' => ['The provided credentials are incorrect.'],
            ]);
        }

        if ($user->isSuspended()) {
            return response()->json([
                'message' => 'Your account has been suspended. Please contact support.',
                'suspended' => true,
            ], 403);
        }

        if (! $user->hasVerifiedEmail()) {
            return response()->json([
                'message' => 'Account is pending verification. Please check your email inbox/spam folder.',
                'verification_required' => true,
            ], 403);
        }

        Auth::guard('web')->login($user);

        if ($request->hasSession()) {
            $request->session()->regenerate();
        }
        $user->loadMissing(['address.region', 'address.province', 'address.city']);
        $activeProfile = $this->activePlayerProfileResolver->resolveForUser($user);

        return response()->json([
            ...$this->serializeProfileResponse($user, $activeProfile),
        ]);
    }

    public function resendVerification(ResendVerificationRequest $request): JsonResponse
    {
        $genericMessage = 'If an unverified account exists for this email address, a verification email has been sent.';
        $user = User::query()->where('email', $request->validated('email'))->first();

        if ($user && ! $user->hasVerifiedEmail()) {
            $user->sendEmailVerificationNotification();
        }

        return response()->json([
            'message' => $genericMessage,
        ]);
    }

    public function forgotPassword(ForgotPasswordRequest $request): JsonResponse
    {
        Password::sendResetLink([
            'email' => (string) $request->validated('email'),
        ]);

        return response()->json([
            'message' => 'If an account exists for this email address, a password reset link has been sent.',
        ]);
    }

    public function resetPassword(ResetPasswordRequest $request): JsonResponse
    {
        $payload = $request->validated();

        $status = Password::reset(
            [
                'email' => (string) $payload['email'],
                'password' => (string) $payload['password'],
                'password_confirmation' => (string) $request->input('password_confirmation'),
                'token' => (string) $payload['token'],
            ],
            function (User $user, string $password): void {
                $user->forceFill([
                    'password' => $password,
                    'remember_token' => Str::random(60),
                ])->save();

                event(new PasswordReset($user));
            }
        );

        if ($status !== Password::PASSWORD_RESET) {
            throw ValidationException::withMessages([
                'email' => [__($status)],
            ]);
        }

        return response()->json([
            'message' => 'Password reset successful. You can now sign in.',
        ]);
    }

    public function verifyEmail(Request $request, int $id, string $hash): JsonResponse|RedirectResponse
    {
        $frontendLogin = rtrim((string) config('app.frontend_url', 'http://localhost:5173'), '/').'/login';
        $user = User::query()->find($id);

        if (! $user || ! hash_equals((string) $hash, sha1($user->getEmailForVerification()))) {
            if ($request->expectsJson()) {
                return response()->json([
                    'message' => 'Invalid verification link.',
                ], 422);
            }

            return redirect($frontendLogin.'?verified=invalid');
        }

        if (! $user->hasVerifiedEmail()) {
            $user->markEmailAsVerified();
            event(new Verified($user));
        }

        if ($request->expectsJson()) {
            return response()->json([
                'message' => 'Email verified successfully.',
            ]);
        }

        return redirect($frontendLogin.'?verified=1');
    }

    public function logout(Request $request): JsonResponse
    {
        if ($request->hasSession()) {
            Auth::guard('web')->logout();
            $request->session()->invalidate();
            $request->session()->regenerateToken();
        }

        $request->setUserResolver(static fn () => null);
        Auth::forgetGuards();

        return response()->json([
            'message' => 'Logged out successfully.',
        ]);
    }

    public function profile(Request $request): JsonResponse
    {
        $user = $request->user();
        abort_if(! $user, 401);

        $user->loadMissing(['address.region', 'address.province', 'address.city']);
        $activeProfile = $this->activePlayerProfileResolver->resolveForRequest($request);

        return response()->json([
            ...$this->serializeProfileResponse($user, $activeProfile),
        ]);
    }

    public function updateProfile(UpdateProfileRequest $request): JsonResponse
    {
        $user = $request->user();
        abort_if(! $user, 401);

        $payload = $request->validated();
        $activeProfile = $this->activePlayerProfileResolver->resolveForRequest($request);

        $resolvedLocation = $request->resolvedLocation();

        if ($activeProfile->kind === 'child') {
            $childProfile = $activeProfile->childProfile()->first();
            abort_if(! $childProfile instanceof ChildProfile, 404);
            $this->applyChildProfilePayload($childProfile, $payload, $resolvedLocation);

            if ($request->boolean('remove_profile_image')) {
                if ($childProfile->profile_image_path) {
                    Storage::disk('public')->delete($childProfile->profile_image_path);
                }

                $childProfile->profile_image_path = null;
            }

            if ($request->hasFile('profile_image')) {
                if ($childProfile->profile_image_path) {
                    Storage::disk('public')->delete($childProfile->profile_image_path);
                }

                $childProfile->profile_image_path = $request
                    ->file('profile_image')
                    ?->store("profile-images/children/{$childProfile->id}", 'public');
            }

            $childProfile->save();
            $this->playerProfileSyncService->syncChildProfile($childProfile->fresh());
        } else {
            $this->applyAccountProfilePayload($user, $payload, $resolvedLocation);

            if ($request->boolean('remove_profile_image')) {
                if ($user->profile_image_path) {
                    Storage::disk('public')->delete($user->profile_image_path);
                }

                $user->profile_image_path = null;
            }

            if ($request->hasFile('profile_image')) {
                if ($user->profile_image_path) {
                    Storage::disk('public')->delete($user->profile_image_path);
                }

                $user->profile_image_path = $request
                    ->file('profile_image')
                    ?->store("profile-images/{$user->id}", 'public');
            }

            $user->save();
            $this->playerProfileSyncService->ensureAccountProfileFor($user->fresh());
        }

        $user->refresh();
        $user->loadMissing(['address.region', 'address.province', 'address.city']);
        $activeProfile = $this->activePlayerProfileResolver->resolveForRequest($request);

        return response()->json([
            'message' => 'Profile updated successfully.',
            ...$this->serializeProfileResponse($user, $activeProfile),
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function serializeProfileResponse(User $user, PlayerProfile $activeProfile): array
    {
        $profiles = $this->activePlayerProfileResolver->listForUser($user);

        return [
            'account' => $this->serializeAccount($user),
            'active_profile' => (new PlayerProfileResource($activeProfile))->resolve(),
            'profiles' => PlayerProfileResource::collection($profiles)->resolve(),
            'user' => $this->serializeUser($user, $activeProfile),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function serializeAccount(User $user): array
    {
        return [
            'id' => $user->id,
            'email' => $user->email,
            'blader_name' => $user->blader_name,
            'roles' => $user->getRoleNames()->values()->all(),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function serializeUser(User $user, PlayerProfile $activeProfile): array
    {
        $capabilities = $this->userCapabilitiesService->toArray($user, $activeProfile);
        $activeRoles = $activeProfile->kind === 'child'
            ? ['player']
            : $user->getRoleNames()->values()->all();

        return [
            'id' => $activeProfile->id,
            'account_user_id' => $user->id,
            'active_profile_id' => $activeProfile->id,
            'active_profile_kind' => $activeProfile->kind,
            'first_name' => $activeProfile->first_name,
            'last_name' => $activeProfile->last_name,
            'gender' => $activeProfile->gender,
            'birthday' => $activeProfile->birthday?->toDateString(),
            'blader_name' => $activeProfile->blader_name,
            'profile_image_path' => $activeProfile->profile_image_path,
            'profile_image_url' => $this->profileImageUrl($activeProfile->profile_image_path),
            'email' => $activeProfile->kind === 'child' ? null : $user->email,
            'email_verified_at' => $activeProfile->kind === 'child' ? null : $user->email_verified_at,
            'roles' => $activeRoles,
            'capabilities' => $capabilities,
            'ranking_points' => (float) (RankingScore::query()
                ->where('player_profile_id', $activeProfile->id)
                ->whereHas('leaderboard', fn ($q) => $q->where('is_active', true)->where('scope_level', 'global'))
                ->sum('points') ?? 0),
            'address' => [
                'region_id' => $activeProfile->region_id,
                'province_id' => $activeProfile->province_id,
                'city_id' => $activeProfile->city_id,
                'region' => $activeProfile->region?->name,
                'province' => $activeProfile->province?->name,
                'city' => $activeProfile->city?->name,
            ],
            'children_count' => $activeProfile->kind === 'child'
                ? null
                : $this->userCapabilitiesService->countManagedChildrenFor($user),
        ];
    }

    /**
     * @param  array<string, mixed>  $payload
     * @param  array{region_id:int,province_id:int,city_id:int}|null  $resolvedLocation
     */
    private function applyAccountProfilePayload(User $user, array $payload, ?array $resolvedLocation): void
    {
        if (array_key_exists('first_name', $payload)) {
            $user->first_name = trim((string) $payload['first_name']);
        }

        if (array_key_exists('last_name', $payload)) {
            $user->last_name = trim((string) $payload['last_name']);
        }

        if (array_key_exists('gender', $payload)) {
            $user->gender = (string) $payload['gender'];
        }

        if (array_key_exists('birthday', $payload)) {
            $user->birthday = $payload['birthday'];
        }

        if ($resolvedLocation !== null) {
            UserAddress::query()->updateOrCreate(
                ['user_id' => $user->id],
                [
                    'region_id' => $resolvedLocation['region_id'],
                    'province_id' => $resolvedLocation['province_id'],
                    'city_id' => $resolvedLocation['city_id'],
                ]
            );
        }
    }

    /**
     * @param  array<string, mixed>  $payload
     * @param  array{region_id:int,province_id:int,city_id:int}|null  $resolvedLocation
     */
    private function applyChildProfilePayload(ChildProfile $childProfile, array $payload, ?array $resolvedLocation): void
    {
        if (array_key_exists('first_name', $payload)) {
            $childProfile->first_name = trim((string) $payload['first_name']);
        }

        if (array_key_exists('last_name', $payload)) {
            $childProfile->last_name = trim((string) $payload['last_name']);
        }

        if (array_key_exists('gender', $payload)) {
            $childProfile->gender = (string) $payload['gender'];
        }

        if (array_key_exists('birthday', $payload)) {
            $childProfile->birthday = $payload['birthday'];
        }

        if ($resolvedLocation !== null) {
            $childProfile->region_id = $resolvedLocation['region_id'];
            $childProfile->province_id = $resolvedLocation['province_id'];
            $childProfile->city_id = $resolvedLocation['city_id'];
        }
    }

    private function profileImageUrl(?string $path): ?string
    {
        if (! $path) {
            return null;
        }

        return Storage::disk('public')->url($path);
    }
}
