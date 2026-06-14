<?php

namespace App\Http\Resources\Api\V1;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Support\Facades\Storage;

class AdminOrganizerGrantResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $today = now()->toDateString();
        $isActiveNow = $this->status === 'active'
            && $this->valid_until
            && $this->valid_until->toDateString() >= $today;

        return [
            'id' => $this->id,
            'user_id' => $this->user_id,
            'source_request_id' => $this->source_request_id,
            'status' => $this->status,
            'valid_until' => $this->valid_until,
            'last_renewed_at' => $this->last_renewed_at,
            'free_tournament_creations_remaining' => (int) ($this->free_tournament_creations_remaining ?? 0),
            'created_at' => $this->created_at,
            'updated_at' => $this->updated_at,
            'is_active_now' => $isActiveNow,
            'user' => $this->whenLoaded('user', function (): ?array {
                if (! $this->user) {
                    return null;
                }

                return [
                    'id' => $this->user->id,
                    'blader_name' => $this->user->blader_name,
                    'email' => $this->user->email,
                    'profile_image_url' => $this->user->profile_image_path
                        ? Storage::disk('public')->url((string) $this->user->profile_image_path)
                        : null,
                ];
            }),
        ];
    }
}
