<?php

namespace App\Http\Controllers\Concerns;

use App\Models\Tournament;
use App\Models\User;
use App\Services\Audit\AuditLogger;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Gate;

/**
 * PRD-36: centralizes the "may this actor manage this tournament?" check for every
 * non-money management endpoint. Authorizes via the TournamentPolicy `manage` gate
 * (organizer owner OR a supervisor) and, when a NON-owner supervisor acts, records
 * an audit row so admin/moderator supervision is traceable.
 */
trait AuthorizesTournamentManagement
{
    /**
     * @param  array<string, mixed>  $auditMetadata
     */
    protected function authorizeTournamentManagement(
        Request $request,
        Tournament $tournament,
        string $auditAction,
        array $auditMetadata = [],
    ): User {
        $user = $request->user();
        abort_if(! $user, Response::HTTP_UNAUTHORIZED);
        abort_unless(Gate::forUser($user)->allows('manage', $tournament), Response::HTTP_FORBIDDEN);

        if ((int) $user->id !== (int) $tournament->organizer_user_id) {
            app(AuditLogger::class)->record($user, $auditAction, $tournament, array_merge([
                'organizer_user_id' => (int) $tournament->organizer_user_id,
            ], $auditMetadata));
        }

        return $user;
    }
}
