<?php

namespace App\Http\Resources\Api\V1;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class TournamentRoundResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'tournament_id' => $this->tournament_id,
            'round_number' => $this->round_number,
            'group_name' => $this->group_name,
            'bracket' => $this->bracket,
            'bracket_type' => $this->bracket_type,
            'group_number' => $this->group_number,
            'matches_count' => $this->whenCounted('matches'),
            'created_at' => $this->created_at,
            'updated_at' => $this->updated_at,
        ];
    }
}
