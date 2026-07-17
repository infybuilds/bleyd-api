<?php

namespace App\Services\Tournament;

use App\Models\PlayerProfile;
use App\Models\Tournament;
use App\Models\TournamentPlayer;
use App\Models\User;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class AddGuestTournamentPlayerService
{
    /**
     * @param  array<string, mixed>  $payload
     */
    public function handle(
        Tournament $tournament,
        User $actor,
        PlayerProfile $activeProfile,
        array $payload,
    ): TournamentPlayer {
        return DB::transaction(function () use ($tournament, $actor, $activeProfile, $payload): TournamentPlayer {
            $lockedTournament = Tournament::query()->whereKey($tournament->id)->lockForUpdate()->firstOrFail();

            $this->ensureOwnerAccountContext($lockedTournament, $actor, $activeProfile);
            $this->ensureRosterCanChange($lockedTournament);
            $this->ensureCapacity($lockedTournament);

            $displayName = Str::squish((string) $payload['blader_name']);
            $normalizedName = TournamentPlayer::normalizeDisplayName($displayName);
            $this->ensureDisplayNameAvailable($lockedTournament, $normalizedName);

            $registration = $lockedTournament->registration()->first();
            $requiresCheckIn = (bool) ($registration?->require_check_in ?? false);

            $player = TournamentPlayer::query()->create([
                'tournament_id' => $lockedTournament->id,
                'user_id' => null,
                'player_profile_id' => null,
                'participant_type' => TournamentPlayer::PARTICIPANT_GUEST,
                'guest_blader_name' => $displayName,
                'guest_blader_name_normalized' => $normalizedName,
                'added_by_user_id' => $actor->id,
                'category_id' => $payload['category_id'] ?? null,
                'status' => $requiresCheckIn ? 'pending' : 'active',
                'checked_in_at' => $requiresCheckIn ? null : now(),
                'checked_in_by' => $requiresCheckIn ? null : $actor->id,
            ]);

            $player->load(['playerProfile', 'category', 'checkedInByUser', 'walletTransactions']);

            return $player;
        });
    }

    public function remove(
        Tournament $tournament,
        User $actor,
        PlayerProfile $activeProfile,
        TournamentPlayer $player,
    ): void {
        DB::transaction(function () use ($tournament, $actor, $activeProfile, $player): void {
            $lockedTournament = Tournament::query()->whereKey($tournament->id)->lockForUpdate()->firstOrFail();
            $lockedPlayer = TournamentPlayer::query()->whereKey($player->id)->lockForUpdate()->firstOrFail();

            $this->ensureOwnerAccountContext($lockedTournament, $actor, $activeProfile);
            abort_if(
                (int) $lockedPlayer->tournament_id !== (int) $lockedTournament->id,
                Response::HTTP_NOT_FOUND,
            );

            if (! $lockedPlayer->isGuest()) {
                throw ValidationException::withMessages([
                    'participant_type' => ['The selected tournament entry is not a guest blader.'],
                ]);
            }

            $this->ensureRosterCanChange($lockedTournament);
            $lockedPlayer->delete();
        });
    }

    private function ensureOwnerAccountContext(
        Tournament $tournament,
        User $actor,
        PlayerProfile $activeProfile,
    ): void {
        abort_if(
            (int) $actor->id !== (int) $tournament->organizer_user_id,
            Response::HTTP_FORBIDDEN,
            'Only the tournament organizer can manage guest bladers.',
        );
        abort_if(
            $activeProfile->kind !== 'account',
            Response::HTTP_FORBIDDEN,
            'Switch to your organizer account profile to manage guest bladers.',
        );
    }

    private function ensureRosterCanChange(Tournament $tournament): void
    {
        if (! in_array($tournament->status, ['draft', 'registration_open', 'registration_closed'], true)) {
            throw ValidationException::withMessages([
                'status' => ['Guest bladers can only be managed during roster setup.'],
            ]);
        }

        if ($tournament->rounds()->exists() || $tournament->matches()->exists()) {
            throw ValidationException::withMessages([
                'status' => ['Guest bladers cannot be added or removed after bracket generation.'],
            ]);
        }
    }

    private function ensureCapacity(Tournament $tournament): void
    {
        $maxPlayers = (int) ($tournament->max_players ?? 0);
        if ($maxPlayers > 0 && $tournament->players()->count() >= $maxPlayers) {
            throw ValidationException::withMessages([
                'max_players' => ['Tournament is already full.'],
            ]);
        }
    }

    private function ensureDisplayNameAvailable(Tournament $tournament, string $normalizedName): void
    {
        $exists = $tournament->players()
            ->with('playerProfile')
            ->get()
            ->contains(
                fn (TournamentPlayer $player): bool => TournamentPlayer::normalizeDisplayName($player->displayName()) === $normalizedName
            );

        if ($exists) {
            throw ValidationException::withMessages([
                'blader_name' => ['That blader name is already used in this tournament.'],
            ]);
        }
    }
}
