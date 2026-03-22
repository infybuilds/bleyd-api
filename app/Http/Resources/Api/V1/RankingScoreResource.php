<?php

namespace App\Http\Resources\Api\V1;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Support\Facades\Storage;

class RankingScoreResource extends JsonResource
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
            'points' => $this->points,
            'wins' => $this->wins,
            'losses' => $this->losses,
            'draws' => $this->draws,
            'matches_played' => $this->matches_played,
            'rank_position' => $this->rank_position,
            'last_activity_at' => $this->last_activity_at,
            'user' => $this->whenLoaded('playerProfile', function (): ?array {
                if (! $this->playerProfile) {
                    return null;
                }

                return [
                    'id' => $this->playerProfile->id,
                    'blader_name' => $this->playerProfile->blader_name,
                    'first_name' => $this->playerProfile->first_name,
                    'last_name' => $this->playerProfile->last_name,
                    'city' => $this->playerProfile->city?->name,
                    'province' => $this->playerProfile->province?->name,
                    'profile_image_path' => $this->playerProfile->profile_image_path,
                    'profile_image_url' => $this->playerProfile->profile_image_path
                        ? Storage::disk('public')->url((string) $this->playerProfile->profile_image_path)
                        : null,
                ];
            }),
            'created_at' => $this->created_at,
            'updated_at' => $this->updated_at,
        ];
    }
}
