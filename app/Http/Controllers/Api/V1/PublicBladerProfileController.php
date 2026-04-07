<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Resources\Api\V1\PublicBladerProfileResource;
use App\Models\PlayerProfile;
use App\Services\Ranking\GetPublicBladerProfileService;

class PublicBladerProfileController extends Controller
{
    public function __construct(
        private readonly GetPublicBladerProfileService $profileService
    ) {}

    public function show(PlayerProfile $playerProfile): PublicBladerProfileResource
    {
        // Restricted users are not publicly visible — 404 avoids leaking
        // account restriction status through a different response code.
        if ($playerProfile->owner?->isSuspended()) {
            abort(404);
        }

        $score = $this->profileService->handle($playerProfile);

        return (new PublicBladerProfileResource($playerProfile))
            ->withScore($score);
    }
}
