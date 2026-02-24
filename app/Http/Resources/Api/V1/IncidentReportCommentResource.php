<?php

namespace App\Http\Resources\Api\V1;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class IncidentReportCommentResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'report_id' => $this->report_id,
            'author_user_id' => $this->author_user_id,
            'comment' => $this->comment,
            'is_internal' => $this->is_internal,
            'author_user' => $this->whenLoaded('authorUser', function (): ?array {
                if (! $this->authorUser) {
                    return null;
                }

                return [
                    'id' => $this->authorUser->id,
                    'name' => $this->authorUser->name,
                    'username' => $this->authorUser->username,
                ];
            }),
            'created_at' => $this->created_at,
            'updated_at' => $this->updated_at,
        ];
    }
}
