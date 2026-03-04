<?php

namespace App\Http\Resources\Api\V1;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class AdminOverviewResource extends JsonResource
{
    /**
     * @return array<string, int>
     */
    public function toArray(Request $request): array
    {
        return [
            'users_total' => (int) data_get($this->resource, 'users_total', 0),
            'tournaments_total' => (int) data_get($this->resource, 'tournaments_total', 0),
            'organizer_requests_pending' => (int) data_get($this->resource, 'organizer_requests_pending', 0),
            'organizer_grants_active' => (int) data_get($this->resource, 'organizer_grants_active', 0),
        ];
    }
}
