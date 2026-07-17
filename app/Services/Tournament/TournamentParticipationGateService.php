<?php

namespace App\Services\Tournament;

use App\Models\Tournament;
use App\Models\TournamentPlayer;
use App\Models\TournamentRegistration;
use Illuminate\Validation\ValidationException;

class TournamentParticipationGateService
{
    public function ensureTournamentOpenForRegistration(Tournament $tournament): void
    {
        if (in_array($tournament->status, ['registration_closed', 'ongoing', 'completed', 'cancelled'], true)) {
            throw ValidationException::withMessages([
                'status' => ['Registration is closed for this tournament.'],
            ]);
        }
    }

    public function ensureSelfWithdrawAllowed(Tournament $tournament, TournamentPlayer $player): void
    {
        // Only a genuine check-in blocks self-withdrawal. When the tournament does
        // not require check-in, registration auto-stamps checked_in_at for bracket
        // bookkeeping (RegisterTournamentPlayerService) — that artifact must not
        // strand the player with no way to back out (PRD-45).
        $requiresCheckIn = (bool) ($tournament->registration?->require_check_in ?? false);

        if ($requiresCheckIn && $player->checked_in_at !== null) {
            throw ValidationException::withMessages([
                'checked_in_at' => ['Checked-in players can no longer withdraw themselves from the tournament.'],
            ]);
        }

        if ($this->hasTournamentStarted($tournament)) {
            throw ValidationException::withMessages([
                'status' => ['You can only withdraw before the tournament starts.'],
            ]);
        }
    }

    public function ensureSelfCheckInAllowed(?TournamentRegistration $registration): void
    {
        if (! $registration || ! $registration->require_check_in) {
            throw ValidationException::withMessages([
                'registration' => ['This tournament does not require check-in.'],
            ]);
        }

        if ($registration->check_in_admin_only) {
            throw ValidationException::withMessages([
                'check_in_admin_only' => ['Check-in must be done by an organizer for this tournament.'],
            ]);
        }
    }

    public function ensureCheckInWindowOpen(Tournament $tournament, TournamentRegistration $registration): void
    {
        if ($registration->check_in_closed_at !== null && now()->greaterThanOrEqualTo($registration->check_in_closed_at)) {
            throw ValidationException::withMessages([
                'check_in_closed_at' => ['Check-in is closed for this tournament.'],
            ]);
        }

        if ($this->hasTournamentStarted($tournament)) {
            throw ValidationException::withMessages([
                'status' => ['Check-in is closed because the tournament has already started.'],
            ]);
        }

        if ($tournament->starts_at === null || ! $registration->check_in_duration || $registration->check_in_duration < 1) {
            return;
        }

        $checkInOpensAt = $tournament->starts_at->copy()->subMinutes((int) $registration->check_in_duration);

        if (now()->lt($checkInOpensAt)) {
            throw ValidationException::withMessages([
                'check_in_duration' => ['Check-in is not open yet.'],
            ]);
        }
    }

    public function hasTournamentStarted(Tournament $tournament): bool
    {
        return in_array($tournament->status, ['ongoing', 'completed', 'cancelled'], true);
    }
}
