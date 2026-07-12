<?php

namespace App\Services\Audit;

use App\Models\AuditLog;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;

class AuditLogger
{
    /**
     * Record a single audit entry. Actor may be null for system-originated events.
     * Snapshots the actor's role so Admin-vs-System filtering stays historically correct.
     *
     * @param  array<string, mixed>  $metadata
     */
    public function record(?User $actor, string $action, ?Model $subject = null, array $metadata = []): AuditLog
    {
        return AuditLog::query()->create([
            'actor_user_id' => $actor?->id,
            'actor_role' => $this->resolveActorRole($actor),
            'action' => $action,
            'subject_type' => $subject?->getMorphClass(),
            'subject_id' => $subject?->getKey(),
            'metadata' => $metadata === [] ? null : $metadata,
            'ip_address' => request()?->ip(),
        ]);
    }

    private function resolveActorRole(?User $actor): ?string
    {
        if ($actor === null) {
            return null;
        }

        foreach (['admin', 'moderator'] as $privileged) {
            if ($actor->hasRole($privileged)) {
                return $privileged;
            }
        }

        return $actor->getRoleNames()->first();
    }
}
