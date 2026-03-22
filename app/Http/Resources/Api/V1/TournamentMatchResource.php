<?php

namespace App\Http\Resources\Api\V1;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class TournamentMatchResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'tournament_id' => $this->tournament_id,
            'round_id' => $this->round_id,
            'station_id' => $this->station_id,
            'participant1_id' => $this->participant1_id,
            'participant2_id' => $this->participant2_id,
            'winner_player_id' => $this->winner_player_id,
            'result' => $this->result,
            'participant1_score' => $this->participant1_score,
            'participant2_score' => $this->participant2_score,
            'next_match_id' => $this->next_match_id,
            'loser_next_match_id' => $this->loser_next_match_id,
            'match_number' => $this->match_number,
            'placement_match_for' => $this->placement_match_for,
            'is_bye' => $this->is_bye,
            'status' => $this->status,
            'scheduled_at' => $this->scheduled_at,
            'finished_at' => $this->finished_at,
            'round' => $this->whenLoaded('round', function (): ?array {
                if (! $this->round) {
                    return null;
                }

                return [
                    'id' => $this->round->id,
                    'round_number' => $this->round->round_number,
                    'bracket' => $this->round->bracket,
                    'bracket_type' => $this->round->bracket_type,
                    'group_number' => $this->round->group_number,
                ];
            }),
            'station' => $this->whenLoaded('station', function (): ?array {
                if (! $this->station) {
                    return null;
                }

                return [
                    'id' => $this->station->id,
                    'name' => $this->station->name,
                    'is_active' => $this->station->is_active,
                ];
            }),
            'participant1' => $this->whenLoaded('participant1', function (): ?array {
                if (! $this->participant1) {
                    return null;
                }

                return [
                    'id' => $this->participant1->id,
                    'user_id' => $this->participant1->player_profile_id,
                    'status' => $this->participant1->status,
                    'blader_name' => $this->participant1->playerProfile?->blader_name,
                ];
            }),
            'participant2' => $this->whenLoaded('participant2', function (): ?array {
                if (! $this->participant2) {
                    return null;
                }

                return [
                    'id' => $this->participant2->id,
                    'user_id' => $this->participant2->player_profile_id,
                    'status' => $this->participant2->status,
                    'blader_name' => $this->participant2->playerProfile?->blader_name,
                ];
            }),
            'winner_player' => $this->whenLoaded('winnerPlayer', function (): ?array {
                if (! $this->winnerPlayer) {
                    return null;
                }

                return [
                    'id' => $this->winnerPlayer->id,
                    'user_id' => $this->winnerPlayer->player_profile_id,
                    'status' => $this->winnerPlayer->status,
                    'blader_name' => $this->winnerPlayer->playerProfile?->blader_name,
                ];
            }),
            'next_match' => $this->whenLoaded('nextMatch', function (): ?array {
                if (! $this->nextMatch) {
                    return null;
                }

                return [
                    'id' => $this->nextMatch->id,
                    'status' => $this->nextMatch->status,
                ];
            }),
            'loser_next_match' => $this->whenLoaded('loserNextMatch', function (): ?array {
                if (! $this->loserNextMatch) {
                    return null;
                }

                return [
                    'id' => $this->loserNextMatch->id,
                    'status' => $this->loserNextMatch->status,
                ];
            }),
            'created_at' => $this->created_at,
            'updated_at' => $this->updated_at,
        ];
    }
}
