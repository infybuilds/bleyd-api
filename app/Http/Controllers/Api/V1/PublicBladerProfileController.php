<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Resources\Api\V1\PublicBladerProfileResource;
use App\Models\User;
use App\Services\Ranking\GetPublicBladerProfileService;

class PublicBladerProfileController extends Controller
{
    public function __construct(
        private readonly GetPublicBladerProfileService $profileService
    ) {}

    public function show(User $user): PublicBladerProfileResource
    {
        // Suspended users are not publicly visible — 404 to avoid leaking
        // suspension status through a different response code.
        if ($user->isSuspended()) {
            abort(404);
        }

        $score = $this->profileService->handle($user);

        return (new PublicBladerProfileResource($user))
            ->withScore($score);
    }
}
