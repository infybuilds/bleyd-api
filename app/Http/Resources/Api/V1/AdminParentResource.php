<?php

namespace App\Http\Resources\Api\V1;

use App\Models\ChildProfile;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class AdminParentResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'blader_name' => $this->blader_name,
            'email' => $this->email,
            'roles' => $this->relationLoaded('roles') ? $this->roles->pluck('name')->all() : null,
            // PRD-03: durable re-review of the parent's verified ID, keyed to their approved request.
            'id_front_image_url' => $this->idImageUrl('id_front_image'),
            'id_back_image_url' => $this->idImageUrl('id_back_image'),
            'children_count' => $this->relationLoaded('childProfiles')
                ? $this->childProfiles->count()
                : ($this->child_profiles_count ?? 0),
            'children' => $this->whenLoaded('childProfiles', function () {
                return $this->childProfiles->map(static fn (ChildProfile $child): array => [
                    'id' => $child->id,
                    'blader_name' => $child->blader_name,
                    'graduated_at' => $child->graduated_at,
                    'is_graduated' => $child->graduated_at !== null,
                ])->all();
            }),
            'created_at' => $this->created_at,
        ];
    }

    /**
     * Resolve the durable request-image URL for this parent's approved parent-access request.
     * Returns null when the relation isn't loaded or no image is stored. Reuses the shared,
     * admin/moderator-gated `request-images.show` endpoint.
     *
     * @param  'id_front_image'|'id_back_image'  $field
     */
    private function idImageUrl(string $field): ?string
    {
        if (! $this->relationLoaded('approvedParentAccessRequest')) {
            return null;
        }

        $sourceRequest = $this->approvedParentAccessRequest;
        if ($sourceRequest === null || ! is_string($sourceRequest->{$field}) || trim($sourceRequest->{$field}) === '') {
            return null;
        }

        return route('request-images.show', [
            'type' => 'parent',
            'requestId' => $sourceRequest->id,
            'field' => $field,
        ]);
    }
}
