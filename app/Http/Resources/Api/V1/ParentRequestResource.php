<?php

namespace App\Http\Resources\Api\V1;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class ParentRequestResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'requester_user_id' => $this->requester_user_id,
            'request_type' => $this->request_type,
            'status' => $this->status,
            'requested_additional_slots' => $this->requested_additional_slots,
            'id_front_image' => $this->id_front_image,
            'id_back_image' => $this->id_back_image,
            'id_front_image_url' => $this->id_front_image
                ? route('request-images.show', [
                    'type' => 'parent',
                    'requestId' => $this->id,
                    'field' => 'id_front_image',
                ])
                : null,
            'id_back_image_url' => $this->id_back_image
                ? route('request-images.show', [
                    'type' => 'parent',
                    'requestId' => $this->id,
                    'field' => 'id_back_image',
                ])
                : null,
            'reviewed_by_user_id' => $this->reviewed_by_user_id,
            'reviewed_at' => $this->reviewed_at,
            'requester_user' => $this->whenLoaded('requesterUser', function (): ?array {
                if (! $this->requesterUser) {
                    return null;
                }

                return [
                    'id' => $this->requesterUser->id,
                    'blader_name' => $this->requesterUser->blader_name,
                    'email' => $this->requesterUser->email,
                ];
            }),
            'reviewed_by_user' => $this->whenLoaded('reviewedByUser', function (): ?array {
                if (! $this->reviewedByUser) {
                    return null;
                }

                return [
                    'id' => $this->reviewedByUser->id,
                    'blader_name' => $this->reviewedByUser->blader_name,
                    'email' => $this->reviewedByUser->email,
                ];
            }),
            'created_at' => $this->created_at,
            'updated_at' => $this->updated_at,
        ];
    }
}
