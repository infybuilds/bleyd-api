<?php

namespace App\Http\Resources\Api\V1;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class IncidentReportResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $actor = $request->user();
        $maskReporter = $actor !== null
            && (int) ($this->reported_user_id ?? 0) === (int) $actor->id
            && (int) ($this->reporter_user_id ?? 0) !== (int) $actor->id
            && ! $actor->hasAnyRole(['admin', 'moderator']);

        return [
            'id' => $this->id,
            'reporter_user_id' => $maskReporter ? null : $this->reporter_user_id,
            'reporter_is_anonymous' => $maskReporter,
            'reported_user_id' => $this->reported_user_id,
            'source_type' => $this->source_type,
            'source_id' => $this->source_id,
            'category' => $this->category,
            'status' => $this->status,
            'severity' => $this->severity,
            'details' => $this->details,
            'resolved_at' => $this->resolved_at,
            'resolved_by_user_id' => $this->resolved_by_user_id,
            'reported_user_strike_count' => $this->reported_user_strike_count !== null
                ? (int) $this->reported_user_strike_count
                : null,
            'reporter_user' => $this->whenLoaded('reporterUser', function () use ($maskReporter): ?array {
                if ($maskReporter) {
                    return null;
                }

                if (! $this->reporterUser) {
                    return null;
                }

                return [
                    'id' => $this->reporterUser->id,
                    'name' => $this->reporterUser->name,
                    'username' => $this->reporterUser->username,
                ];
            }),
            'reported_user' => $this->whenLoaded('reportedUser', function (): ?array {
                if (! $this->reportedUser) {
                    return null;
                }

                return [
                    'id' => $this->reportedUser->id,
                    'name' => $this->reportedUser->name,
                    'username' => $this->reportedUser->username,
                ];
            }),
            'resolved_by_user' => $this->whenLoaded('resolvedByUser', function (): ?array {
                if (! $this->resolvedByUser) {
                    return null;
                }

                return [
                    'id' => $this->resolvedByUser->id,
                    'name' => $this->resolvedByUser->name,
                    'username' => $this->resolvedByUser->username,
                ];
            }),
            'can_chat' => in_array($this->status, ['open', 'under_review']),
            'created_at' => $this->created_at,
            'updated_at' => $this->updated_at,
        ];
    }
}
