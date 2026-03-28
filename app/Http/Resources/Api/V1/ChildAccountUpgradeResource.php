<?php

namespace App\Http\Resources\Api\V1;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class ChildAccountUpgradeResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $childProfile = $this->resource->relationLoaded('childProfile')
            ? $this->resource->childProfile
            : null;

        return [
            'id' => $this->resource->id,
            'status' => $this->resource->status,
            'email_hint' => $this->maskEmail($this->resource->email),
            'expires_at' => $this->resource->expires_at?->toIso8601String(),
            'completed_at' => $this->resource->completed_at?->toIso8601String(),
            'child_profile' => [
                'id' => $this->resource->child_profile_id,
                'blader_name' => $childProfile?->blader_name,
                'first_name' => $childProfile?->first_name,
                'last_name' => $childProfile?->last_name,
            ],
        ];
    }

    private function maskEmail(?string $email): ?string
    {
        if (! $email || ! str_contains($email, '@')) {
            return null;
        }

        [$localPart, $domain] = explode('@', $email, 2);
        $localPrefix = substr($localPart, 0, 1);

        return sprintf('%s***@%s', $localPrefix !== false ? $localPrefix : '', $domain);
    }
}
