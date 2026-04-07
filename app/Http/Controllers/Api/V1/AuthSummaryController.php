<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Resources\Api\V1\AuthSummaryResource;
use App\Models\User;
use App\Services\Auth\ActivePlayerProfileResolver;
use App\Services\Auth\AuthSummaryPayloadService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

class AuthSummaryController extends Controller
{
    public function __construct(
        private readonly ActivePlayerProfileResolver $activePlayerProfileResolver,
        private readonly AuthSummaryPayloadService $authSummaryPayloadService,
    ) {}

    public function show(Request $request): JsonResponse
    {
        $user = $request->user('sanctum') ?? $request->user() ?? Auth::guard('web')->user();

        if (! $user instanceof User) {
            return (new AuthSummaryResource($this->authSummaryPayloadService->guestPayload()))
                ->response();
        }

        $activeProfile = $this->activePlayerProfileResolver->resolveForUser(
            $user,
            $request->header(ActivePlayerProfileResolver::HEADER_NAME),
        );

        return (new AuthSummaryResource(
            $this->authSummaryPayloadService->summaryPayload($user, $activeProfile)
        ))->response();
    }
}
