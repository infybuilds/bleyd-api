<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Services\Admin\AdminUserSuspensionService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class AdminUserController extends Controller
{
    public function __construct(private readonly AdminUserSuspensionService $suspensionService) {}

    public function suspend(Request $request, User $user): JsonResponse
    {
        $validated = $request->validate([
            'reason' => ['nullable', 'string', 'max:500'],
        ]);

        $updated = $this->suspensionService->suspend($user, $validated['reason'] ?? null);

        return response()->json([
            'message' => 'Account suspended.',
            'suspended_at' => $updated->suspended_at,
            'suspension_reason' => $updated->suspension_reason,
        ]);
    }

    public function unsuspend(User $user): JsonResponse
    {
        $this->suspensionService->unsuspend($user);

        return response()->json(['message' => 'Account suspension lifted.']);
    }
}
