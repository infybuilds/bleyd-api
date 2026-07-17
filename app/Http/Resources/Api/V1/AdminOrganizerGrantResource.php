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
            // PRD-03: durable ID re-view — resolve the verified ID from the retained source
            // request so admins can re-verify an approved organizer at any time.
            'id_front_image_url' => $this->idImageUrl('id_front_image'),
            'id_back_image_url' => $this->idImageUrl('id_back_image'),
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

    /**
     * Resolve a verified-ID image URL from the retained source request (PRD-03), or null when
     * the source request / image is unavailable. Only resolves from the loaded relation.
     *
     * @param  'id_front_image'|'id_back_image'  $field
     */
    private function idImageUrl(string $field): ?string
    {
        if (! $this->relationLoaded('sourceRequest')) {
            return null;
        }

        $sourceRequest = $this->sourceRequest;
        if ($sourceRequest === null || ! is_string($sourceRequest->{$field}) || trim($sourceRequest->{$field}) === '') {
            return null;
        }

        return route('request-images.show', [
            'type' => 'organizer',
            'requestId' => $sourceRequest->id,
            'field' => $field,
        ]);
    }
}
