<?php

namespace App\Http\Resources\Api\V1;

use App\Models\Battle;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class DuelHistoryResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        /** @var Battle $battle */
        $battle = $this->resource;
        $actorId = max(
            0,
            (int) ($battle->resolved_actor_profile_id ?? $request->header('X-Resolved-Active-Player-Profile', '0'))
        );

        $isTarget = $actorId > 0 && (int) $battle->player_profile_id === $actorId;
        $opponent = $isTarget ? $battle->challengerProfile : $battle->playerProfile;

        return [
            'id' => $battle->id,
            'duel_code' => $battle->battle_code,
            'status' => $battle->status,
            'result' => $this->resolveActorResult($battle, $actorId),
            'opponent' => $opponent ? [
                'id' => $opponent->id,
                'blader_name' => $opponent->blader_name,
            ] : null,
            'points_delta' => $battle->actor_points_delta !== null
                ? (float) $battle->actor_points_delta
                : null,
            'duration_seconds' => $this->resolveDurationSeconds($battle),
            'started_at' => $battle->started_at,
            'ended_at' => $battle->ended_at,
            'occurred_at' => $battle->ended_at ?? $battle->created_at,
            'created_at' => $battle->created_at,
            'updated_at' => $battle->updated_at,
        ];
    }

    private function resolveActorResult(Battle $battle, int $actorId): string
    {
        if ($battle->status !== 'game_over' || $actorId <= 0) {
            return match ($battle->status) {
                'cancelled', 'declined', 'invalid', 'reported' => $battle->status,
                default => 'pending',
            };
        }

        if ((int) ($battle->winner_profile_id ?? 0) === $actorId) {
            return 'win';
        }

        if ((int) ($battle->loser_profile_id ?? 0) === $actorId) {
            return 'loss';
        }

        return 'pending';
    }

    private function resolveDurationSeconds(Battle $battle): ?int
    {
        if (! $battle->started_at || ! $battle->ended_at) {
            return null;
        }

        if ($battle->ended_at->lt($battle->started_at)) {
            return null;
        }

        return (int) $battle->started_at->diffInSeconds($battle->ended_at);
    }
}
