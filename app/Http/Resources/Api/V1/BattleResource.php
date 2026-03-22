<?php

namespace App\Http\Resources\Api\V1;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class BattleResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $isTimedOutPreStartDuel = $this->status === 'invalid'
            && $this->started_at === null
            && (int) ($this->result_conflict_count ?? 0) === 0
            && $this->winner_profile_id === null
            && $this->loser_profile_id === null
            && ! (bool) $this->winner_validated
            && ! (bool) $this->challenger_validated;

        return [
            'id' => $this->id,
            'user_id' => $this->player_profile_id,
            'challenger_id' => $this->challenger_profile_id,
            'winner_user_id' => $this->winner_profile_id,
            'loser_user_id' => $this->loser_profile_id,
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
            'can_report_opponent' => in_array($this->status, ['finalizing', 'invalid'], true),
            'user' => $this->whenLoaded('playerProfile', function (): ?array {
                if (! $this->playerProfile) {
                    return null;
                }

                return [
                    'id' => $this->playerProfile->id,
                    'blader_name' => $this->playerProfile->blader_name,
                ];
            }),
            'challenger' => $this->whenLoaded('challengerProfile', function (): ?array {
                if (! $this->challengerProfile) {
                    return null;
                }

                return [
                    'id' => $this->challengerProfile->id,
                    'blader_name' => $this->challengerProfile->blader_name,
                ];
            }),
            'winner_user' => $this->whenLoaded('winnerProfile', function (): ?array {
                if (! $this->winnerProfile) {
                    return null;
                }

                return [
                    'id' => $this->winnerProfile->id,
                    'blader_name' => $this->winnerProfile->blader_name,
                ];
            }),
            'loser_user' => $this->whenLoaded('loserProfile', function (): ?array {
                if (! $this->loserProfile) {
                    return null;
                }

                return [
                    'id' => $this->loserProfile->id,
                    'blader_name' => $this->loserProfile->blader_name,
                ];
            }),
            'created_at' => $this->created_at,
            'updated_at' => $this->updated_at,
        ];
    }
}
