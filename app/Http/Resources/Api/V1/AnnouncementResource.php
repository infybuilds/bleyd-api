<?php

namespace App\Http\Resources\Api\V1;

use App\Services\Support\RichTextSanitizer;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class AnnouncementResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        /** @var RichTextSanitizer $richTextSanitizer */
        $richTextSanitizer = app(RichTextSanitizer::class);

        return [
            'id' => $this->id,
            'title' => $this->title,
            'content' => $richTextSanitizer->sanitize($this->content) ?? '',
            'status' => $this->status,
            'author_user_id' => $this->author_user_id,
            'expires_at' => $this->expires_at,
            'created_at' => $this->created_at,
            'updated_at' => $this->updated_at,
            'author' => $this->whenLoaded('author', function (): ?array {
                if (! $this->author) {
                    return null;
                }

                return [
                    'id' => $this->author->id,
                    'blader_name' => $this->author->blader_name,
                ];
            }),
        ];
    }
}
