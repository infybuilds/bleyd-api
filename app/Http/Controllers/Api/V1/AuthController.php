<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\LoginRequest;
use App\Http\Requests\Api\V1\RegisterRequest;
use App\Http\Requests\Api\V1\ResendVerificationRequest;
use App\Http\Requests\Api\V1\UpdateProfileRequest;
use App\Models\User;
use App\Models\UserAddress;
use App\Services\Auth\UserCapabilitiesService;
use Illuminate\Auth\Events\Verified;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Spatie\Permission\Models\Role;

class AuthController extends Controller
{
    public function __construct(
        private readonly UserCapabilitiesService $userCapabilitiesService
    ) {}

    public function register(RegisterRequest $request): JsonResponse
    {
        $payload = $request->validated();
        $location = $request->resolvedLocation();

        $user = DB::transaction(function () use ($payload, $location): User {
            $firstName = trim((string) $payload['first_name']);
            $lastName = trim((string) $payload['last_name']);
            $fullName = trim("{$firstName} {$lastName}");

            $user = User::query()->create([
                'name' => $fullName,
                'first_name' => $firstName,
                'last_name' => $lastName,
                'gender' => $payload['gender'],
                'username' => $payload['username'],
                'email' => $payload['email'],
                'password' => $payload['password'],
            ]);

            UserAddress::query()->create([
                'user_id' => $user->id,
                'region_id' => $location['region_id'],
                'province_id' => $location['province_id'],
                'city_id' => $location['city_id'],
            ]);

            $playerRole = Role::findOrCreate('player', 'sanctum');
            $user->assignRole($playerRole);

            return $user;
        });

        if ($request->hasFile('profile_image')) {
            $user->profile_image_path = $this->storeProfileImage($request->file('profile_image'), (int) $user->id);
            $user->save();
        }

        $user->load(['address.region', 'address.province', 'address.city']);
        $user->sendEmailVerificationNotification();

        return response()->json([
            'message' => 'Registration successful. Please verify your email before login.',
            'user' => $this->serializeUser($user),
        ], 201);
    }

    public function login(LoginRequest $request): JsonResponse
    {
        $payload = $request->validated();
        $login = $payload['login'];

        $user = User::query()
            ->where(function ($query) use ($login): void {
                $query->where('email', $login)->orWhere('username', $login);
            })
            ->first();

        if (! $user || ! Hash::check($payload['password'], $user->password)) {
            throw ValidationException::withMessages([
                'login' => ['The provided credentials are incorrect.'],
            ]);
        }

        if (! $user->hasVerifiedEmail()) {
            return response()->json([
                'message' => 'Account is pending verification. Please check your email inbox/spam folder.',
                'verification_required' => true,
            ], 403);
        }

        $token = $user->createToken($payload['device_name'])->plainTextToken;
        $user->loadMissing(['address.region', 'address.province', 'address.city']);

        return response()->json([
            'token_type' => 'Bearer',
            'access_token' => $token,
            'user' => $this->serializeUser($user),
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

    public function verifyEmail(Request $request, int $id, string $hash): JsonResponse
    {
        $user = User::query()->findOrFail($id);

        if (! hash_equals((string) $hash, sha1($user->getEmailForVerification()))) {
            abort(403, 'Invalid verification link.');
        }

        if ($user->hasVerifiedEmail()) {
            return response()->json([
                'message' => 'Email already verified.',
            ]);
        }

        if ($user->markEmailAsVerified()) {
            event(new Verified($user));
        }

        return response()->json([
            'message' => 'Email verified successfully.',
        ]);
    }

    public function logout(Request $request): JsonResponse
    {
        $user = $request->user();

        if ($user && $user->currentAccessToken()) {
            $user->currentAccessToken()->delete();
        }

        return response()->json([
            'message' => 'Logged out successfully.',
        ]);
    }

    public function profile(Request $request): JsonResponse
    {
        $user = $request->user();
        abort_if(! $user, 401);

        $user->loadMissing(['address.region', 'address.province', 'address.city']);

        return response()->json([
            'user' => $this->serializeUser($user),
        ]);
    }

    public function updateProfile(UpdateProfileRequest $request): JsonResponse
    {
        $user = $request->user();
        abort_if(! $user, 401);

        $payload = $request->validated();

        if (array_key_exists('first_name', $payload)) {
            $user->first_name = trim((string) $payload['first_name']);
        }

        if (array_key_exists('last_name', $payload)) {
            $user->last_name = trim((string) $payload['last_name']);
        }

        if (array_key_exists('first_name', $payload) || array_key_exists('last_name', $payload)) {
            $firstName = trim((string) $user->first_name);
            $lastName = trim((string) $user->last_name);
            $user->name = trim("{$firstName} {$lastName}");
        }

        if (array_key_exists('gender', $payload)) {
            $user->gender = (string) $payload['gender'];
        }

        if (array_key_exists('username', $payload)) {
            $user->username = trim((string) $payload['username']);
        }

        $removeProfileImage = $request->boolean('remove_profile_image');
        $existingProfileImagePath = $user->profile_image_path;

        if ($request->hasFile('profile_image')) {
            $user->profile_image_path = $this->storeProfileImage($request->file('profile_image'), (int) $user->id);
            $removeProfileImage = false;
        }

        if ($removeProfileImage) {
            $user->profile_image_path = null;
        }

        $user->save();

        if (($request->hasFile('profile_image') || $removeProfileImage) && $existingProfileImagePath) {
            Storage::disk('public')->delete($existingProfileImagePath);
        }

        $resolvedLocation = $request->resolvedLocation();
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

        $user->refresh();
        $user->loadMissing(['address.region', 'address.province', 'address.city']);

        return response()->json([
            'message' => 'Profile updated successfully.',
            'user' => $this->serializeUser($user),
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function serializeUser(User $user): array
    {
        return [
            'id' => $user->id,
            'name' => $user->name,
            'first_name' => $user->first_name,
            'last_name' => $user->last_name,
            'gender' => $user->gender,
            'username' => $user->username,
            'profile_image_path' => $user->profile_image_path,
            'profile_image_url' => $this->profileImageUrl($user->profile_image_path),
            'email' => $user->email,
            'email_verified_at' => $user->email_verified_at,
            'roles' => $user->getRoleNames()->values()->all(),
            'capabilities' => $this->userCapabilitiesService->toArray($user),
            'address' => $user->address ? [
                'region_id' => $user->address->region_id,
                'province_id' => $user->address->province_id,
                'city_id' => $user->address->city_id,
                'region' => $user->address->region?->name,
                'province' => $user->address->province?->name,
                'city' => $user->address->city?->name,
            ] : null,
        ];
    }

    private function storeProfileImage(UploadedFile $file, int $userId): string
    {
        $extension = $file->getClientOriginalExtension();
        $safeExtension = $extension !== '' ? strtolower($extension) : 'jpg';
        $filename = (string) Str::uuid().'.'.$safeExtension;

        return $file->storeAs("profile-images/{$userId}", $filename, 'public');
    }

    private function profileImageUrl(?string $path): ?string
    {
        if (! $path) {
            return null;
        }

        return Storage::disk('public')->url($path);
    }
}
