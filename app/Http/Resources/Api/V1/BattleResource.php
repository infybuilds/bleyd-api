<?php

namespace App\Http\Resources\Api\V1;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class BattleResource extends JsonResource
{
    private const REPORT_CONFLICT_THRESHOLD = 3;

    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $isTimedOutPreStartDuel = $this->status === 'invalid'
            && $this->started_at === null
            && (int) ($this->result_conflict_count ?? 0) === 0
            && $this->winner_user_id === null
            && $this->loser_user_id === null
            && ! (bool) $this->winner_validated
            && ! (bool) $this->challenger_validated;

        return [
            'id' => $this->id,
            'user_id' => $this->user_id,
            'challenger_id' => $this->challenger_id,
            'winner_user_id' => $this->winner_user_id,
            'loser_user_id' => $this->loser_user_id,
            'duel_code' => $this->battle_code,
            'status' => $this->status,
            'duel_mode' => $this->mode,
            'started_at' => $this->started_at,
            'ended_at' => $this->ended_at,
            'winner_validated' => (bool) $this->winner_validated,
            'challenger_validated' => (bool) $this->challenger_validated,
            'actor_points_delta' => $this->actor_points_delta !== null
                ? (float) $this->actor_points_delta
                : null,
            'result_conflict_count' => (int) ($this->result_conflict_count ?? 0),
            'timed_out' => $isTimedOutPreStartDuel,
            'can_report_opponent' => (bool) (
                in_array($this->status, ['finalizing', 'invalid'], true)
                && (int) ($this->result_conflict_count ?? 0) >= self::REPORT_CONFLICT_THRESHOLD
            ),
            'user' => $this->whenLoaded('user', function (): ?array {
                if (! $this->user) {
                    return null;
                }

                return [
                    'id' => $this->user->id,
                    'username' => $this->user->username,
                    'name' => $this->user->name,
                ];
            }),
            'challenger' => $this->whenLoaded('challenger', function (): ?array {
                if (! $this->challenger) {
                    return null;
                }

                return [
                    'id' => $this->challenger->id,
                    'username' => $this->challenger->username,
                    'name' => $this->challenger->name,
                ];
            }),
            'winner_user' => $this->whenLoaded('winnerUser', function (): ?array {
                if (! $this->winnerUser) {
                    return null;
                }

                return [
                    'id' => $this->winnerUser->id,
                    'username' => $this->winnerUser->username,
                    'name' => $this->winnerUser->name,
                ];
            }),
            'loser_user' => $this->whenLoaded('loserUser', function (): ?array {
                if (! $this->loserUser) {
                    return null;
                }

                return [
                    'id' => $this->loserUser->id,
                    'username' => $this->loserUser->username,
                    'name' => $this->loserUser->name,
                ];
            }),
            'created_at' => $this->created_at,
            'updated_at' => $this->updated_at,
        ];
    }
}
