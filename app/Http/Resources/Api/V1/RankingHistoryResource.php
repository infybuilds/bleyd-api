<?php

namespace App\Http\Resources\Api\V1;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class RankingHistoryResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'leaderboard_id' => $this->leaderboard_id,
            'user_id' => $this->player_profile_id,
            'source_type' => $this->source_type,
            'source_id' => $this->source_id,
            'points_delta' => $this->points_delta,
            'occurred_at' => $this->occurred_at,
            'note' => $this->note,
            'user' => $this->whenLoaded('playerProfile', function (): ?array {
                if (! $this->playerProfile) {
                    return null;
                }

                return [
                    'id' => $this->playerProfile->id,
                    'blader_name' => $this->playerProfile->blader_name,
                ];
            }),
            'created_at' => $this->created_at,
            'updated_at' => $this->updated_at,
        ];
    }
}
