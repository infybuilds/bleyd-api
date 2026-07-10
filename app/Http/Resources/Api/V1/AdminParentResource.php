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
}
