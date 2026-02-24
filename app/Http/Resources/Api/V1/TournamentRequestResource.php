<?php

namespace App\Http\Resources\Api\V1;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class TournamentRequestResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'requester_user_id' => $this->requester_user_id,
            'status' => $this->status,
            'expires_on' => $this->expires_on,
            'requester_user' => $this->whenLoaded('requesterUser', function (): ?array {
                if (! $this->requesterUser) {
                    return null;
                }

                return [
                    'id' => $this->requesterUser->id,
                    'name' => $this->requesterUser->name,
                    'username' => $this->requesterUser->username,
                    'email' => $this->requesterUser->email,
                ];
            }),
            'created_at' => $this->created_at,
            'updated_at' => $this->updated_at,
        ];
    }
}
