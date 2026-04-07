<?php

namespace App\Http\Resources\Api\V1;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class AdminUserRestrictionResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $isSuspended = $this->resource->isSuspended();

        return [
            'id' => $this->resource->id,
            'is_suspended' => $isSuspended,
            'suspended_at' => $isSuspended ? $this->resource->suspended_at : null,
            'suspension_ends_at' => $isSuspended ? $this->resource->suspension_ends_at : null,
            'suspension_reason' => $isSuspended ? $this->resource->suspension_reason : null,
        ];
    }
}
