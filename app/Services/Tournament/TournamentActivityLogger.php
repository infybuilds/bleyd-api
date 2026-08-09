<?php

namespace App\Services\Tournament;

use App\Models\Tournament;
use App\Models\TournamentActivityLog;
use App\Models\User;
use Illuminate\Support\Facades\Auth;

class TournamentActivityLogger
{
    /**
     * @param  array<string, mixed>  $metadata
     */
    public function record(
        Tournament $tournament,
        string $category,
        string $action,
        string $description,
        array $metadata = [],
        ?User $actor = null,
    ): TournamentActivityLog {
        $resolvedActor = $actor ?? Auth::user();
        $resolvedActor = $resolvedActor instanceof User ? $resolvedActor : null;

        return TournamentActivityLog::query()->create([
            'tournament_id' => $tournament->id,
            'actor_user_id' => $resolvedActor?->id,
            'actor_name' => $this->actorName($resolvedActor),
            'actor_role' => $resolvedActor?->getRoleNames()->first(),
            'category' => $category,
            'action' => $action,
            'description' => $description,
            'metadata' => $metadata === [] ? null : $metadata,
        ]);
    }

    private function actorName(?User $actor): string
    {
        if (! $actor) {
            return 'Bleyd system';
        }

        foreach ([$actor->blader_name, trim("{$actor->first_name} {$actor->last_name}"), $actor->email] as $name) {
            if (is_string($name) && trim($name) !== '') {
                return trim($name);
            }
        }

        return "User #{$actor->id}";
    }
}
