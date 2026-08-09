<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Resources\Api\V1\TournamentActivityLogResource;
use App\Models\Tournament;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;

class TournamentActivityLogController extends Controller
{
    public function index(Request $request, Tournament $tournament): AnonymousResourceCollection
    {
        $validated = $request->validate([
            'category' => ['nullable', 'string', 'in:tournament,registration,fee,bracket,match,station'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);

        $logs = $tournament->activityLogs()
            ->when(
                $validated['category'] ?? null,
                fn ($query, string $category) => $query->where('category', $category),
            )
            ->latest('created_at')
            ->latest('id')
            ->paginate((int) ($validated['per_page'] ?? 30))
            ->appends($request->query());

        return TournamentActivityLogResource::collection($logs);
    }
}
