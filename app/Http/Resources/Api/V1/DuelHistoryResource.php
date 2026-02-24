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
        $actor = $request->user();
        $actorId = $actor ? (int) $actor->id : 0;

        $isTarget = $actorId > 0 && (int) $battle->user_id === $actorId;
        $opponent = $isTarget ? $battle->challenger : $battle->user;

        return [
            'id' => $battle->id,
            'duel_code' => $battle->battle_code,
            'status' => $battle->status,
            'result' => $this->resolveActorResult($battle, $actorId),
            'opponent' => $opponent ? [
                'id' => $opponent->id,
                'username' => $opponent->username,
                'name' => $opponent->name,
            ] : null,
            'points_delta' => $battle->actor_points_delta !== null
                ? (float) $battle->actor_points_delta
                : null,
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

        if ((int) ($battle->winner_user_id ?? 0) === $actorId) {
            return 'win';
        }

        if ((int) ($battle->loser_user_id ?? 0) === $actorId) {
            return 'loss';
        }

        return 'pending';
    }
}
