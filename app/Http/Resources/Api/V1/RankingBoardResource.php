<?php

namespace App\Http\Resources\Api\V1;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class RankingBoardResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'ruleset_id' => $this->ruleset_id,
            'scope_level' => $this->scope_level,
            'region_id' => $this->region_id,
            'province_id' => $this->province_id,
            'city_id' => $this->city_id,
            'barangay_id' => $this->barangay_id,
            'season_key' => $this->season_key,
            'starts_at' => $this->starts_at,
            'ends_at' => $this->ends_at,
            'is_active' => $this->is_active,
            'ruleset' => $this->whenLoaded('ruleset', function (): ?array {
                if (! $this->ruleset) {
                    return null;
                }

                return [
                    'id' => $this->ruleset->id,
                    'code' => $this->ruleset->code,
                    'name' => $this->ruleset->name,
                    'source_domain' => $this->ruleset->source_domain,
                    'is_active' => $this->ruleset->is_active,
                ];
            }),
            'region' => $this->whenLoaded('region', function (): ?array {
                if (! $this->region) {
                    return null;
                }

                return [
                    'id' => $this->region->id,
                    'name' => $this->region->name,
                ];
            }),
            'province' => $this->whenLoaded('province', function (): ?array {
                if (! $this->province) {
                    return null;
                }

                return [
                    'id' => $this->province->id,
                    'name' => $this->province->name,
                ];
            }),
            'city' => $this->whenLoaded('city', function (): ?array {
                if (! $this->city) {
                    return null;
                }

                return [
                    'id' => $this->city->id,
                    'name' => $this->city->name,
                ];
            }),
            'barangay' => $this->whenLoaded('barangay', function (): ?array {
                if (! $this->barangay) {
                    return null;
                }

                return [
                    'id' => $this->barangay->id,
                    'name' => $this->barangay->name,
                ];
            }),
            'created_at' => $this->created_at,
            'updated_at' => $this->updated_at,
        ];
    }
}
