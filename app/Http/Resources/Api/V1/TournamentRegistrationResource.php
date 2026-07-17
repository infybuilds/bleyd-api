<?php

namespace App\Http\Resources\Api\V1;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class TournamentRegistrationResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'tournament_id' => $this->tournament_id,
            'registration_type' => $this->registration_type,
            'fee_type' => $this->fee_type,
            'fee_amount' => $this->fee_amount,
            'require_payment' => $this->require_payment,
            'require_approval' => $this->require_approval,
            'require_check_in' => $this->require_check_in,
            'check_in_duration' => $this->check_in_duration,
            'check_in_admin_only' => $this->check_in_admin_only,
            'check_in_closed_at' => $this->check_in_closed_at,
            'is_tentative' => $this->is_tentative,
            'timezone' => $this->timezone,
            'registration_start_at' => $this->registration_start_at,
            'created_at' => $this->created_at,
            'updated_at' => $this->updated_at,
        ];
    }
}
