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
            'user_id' => $this->user_id,
            'points' => $this->points,
            'wins' => $this->wins,
            'losses' => $this->losses,
            'draws' => $this->draws,
            'matches_played' => $this->matches_played,
            'rank_position' => $this->rank_position,
            'last_activity_at' => $this->last_activity_at,
            'user' => $this->whenLoaded('user', function (): ?array {
                if (! $this->user) {
                    return null;
                }

                return [
                    'id' => $this->user->id,
                    'name' => $this->user->name,
                    'first_name' => $this->user->first_name,
                    'last_name' => $this->user->last_name,
                    'username' => $this->user->username,
                    'city' => $this->user->address?->city?->name,
                    'province' => $this->user->address?->province?->name,
                    'profile_image_path' => $this->user->profile_image_path,
                    'profile_image_url' => $this->user->profile_image_path
                        ? Storage::disk('public')->url((string) $this->user->profile_image_path)
                        : null,
                    'suspended_at' => $this->user->suspended_at,
                ];
            }),
            'created_at' => $this->created_at,
            'updated_at' => $this->updated_at,
        ];
    }
}
