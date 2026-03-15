<?php

namespace App\Http\Resources\Api\V1;

use App\Models\RankingScore;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class PublicBladerProfileResource extends JsonResource
{
    /**
     * The resolved RankingScore for the active duel ranking board.
     * Null when the user has no score entry yet.
     */
    private ?RankingScore $score;

    public function withScore(?RankingScore $score): static
    {
        $this->score = $score;

        return $this;
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id'             => $this->id,
            'username'       => $this->username,
            'first_name'     => $this->first_name,
            'last_name'      => $this->last_name,
            'city'           => $this->address?->city?->name,
            'province'       => $this->address?->province?->name,
            'ranking_points' => $this->score ? (float) $this->score->points : 0.0,
            'wins'           => $this->score?->wins ?? 0,
            'losses'         => $this->score?->losses ?? 0,
            'rank_position'  => $this->score?->rank_position,
        ];
    }
}
