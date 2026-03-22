<?php

namespace App\Http\Resources\Api\V1;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Support\Facades\Storage;

class ChildProfileResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->resource->id,
            'blader_name' => $this->resource->blader_name,
            'first_name' => $this->resource->first_name,
            'last_name' => $this->resource->last_name,
            'gender' => $this->resource->gender,
            'birthday' => $this->resource->birthday?->toDateString(),
            'profile_image_path' => $this->resource->profile_image_path,
            'profile_image_url' => $this->resource->profile_image_path
                ? Storage::disk('public')->url((string) $this->resource->profile_image_path)
                : null,
            'address' => [
                'region_id' => $this->resource->region_id,
                'province_id' => $this->resource->province_id,
                'city_id' => $this->resource->city_id,
                'region' => $this->resource->region?->name,
                'province' => $this->resource->province?->name,
                'city' => $this->resource->city?->name,
            ],
            'created_at' => $this->resource->created_at?->toIso8601String(),
            'updated_at' => $this->resource->updated_at?->toIso8601String(),
        ];
    }
}
