<?php

namespace App\Http\Middleware;

use App\Models\Tournament;
use App\Models\User;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class EnsureTournamentIsVisible
{
    /**
     * Handle an incoming request.
     *
     * @param  \Closure(\Illuminate\Http\Request): (\Symfony\Component\HttpFoundation\Response)  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        $tournament = $request->route('tournament');

        if (! $tournament instanceof Tournament || $tournament->visibility === 'public') {
            return $next($request);
        }

        $viewer = $request->user('sanctum') ?? $request->user();

        abort_unless(
            $viewer instanceof User && $this->canViewPrivateTournament($viewer, $tournament),
            Response::HTTP_NOT_FOUND
        );

        return $next($request);
    }

    private function canViewPrivateTournament(User $viewer, Tournament $tournament): bool
    {
        if (
            (int) $viewer->id === (int) $tournament->organizer_user_id
            || $viewer->hasAnyRole(['admin', 'moderator'])
        ) {
            return true;
        }

        return $tournament->players()
            ->where('user_id', (int) $viewer->id)
            ->whereIn('status', ['pending', 'active'])
            ->exists();
    }
}
