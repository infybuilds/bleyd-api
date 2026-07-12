<?php

namespace App\Policies;

use App\Models\Tournament;
use App\Models\User;
use App\Services\Auth\UserCapabilitiesService;

class TournamentPolicy
{
    public function __construct(
        private readonly UserCapabilitiesService $capabilities,
    ) {}

    /**
     * PRD-36: who may manage a tournament — the organizer owner, or a supervisor
     * (admin / moderator via `can_supervise_tournaments`). This gate covers the
     * non-money management surface: edit settings, approve/decline joins, seed
     * reassignment, and bracket / round / station / match management.
     *
     * Money-moving actions (refund, paid-player removal, withdrawal approve/decline)
     * are NOT routed through this policy — they stay owner-only in their controllers.
     */
    public function manage(User $user, Tournament $tournament): bool
    {
        return $this->isOrganizerOwner($user, $tournament)
            || $this->capabilities->canSuperviseTournaments($user);
    }

    public function isOrganizerOwner(User $user, Tournament $tournament): bool
    {
        return (int) $user->id === (int) $tournament->organizer_user_id;
    }
}
