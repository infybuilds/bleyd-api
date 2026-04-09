<?php

namespace App\Services\Tournament;

use App\Models\Tournament;
use App\Models\TournamentPlayer;
use App\Models\User;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;

class DeleteTournamentService
{
    /**
     * @var list<string>
     */
    private const ORGANIZER_DELETABLE_STATUSES = [
        'draft',
        'registration_open',
        'registration_closed',
    ];

    public function canDelete(?User $user, Tournament $tournament): bool
    {
        if (! $user instanceof User) {
            return false;
        }

        if ($this->isAdmin($user)) {
            return true;
        }

        return $this->isOrganizerOwnerWithActiveGrant($user, $tournament)
            && $this->isOrganizerSafeStatus($tournament);
    }

    public function handle(User $user, Tournament $tournament): void
    {
        if ($this->isAdmin($user)) {
            $this->deleteTournament($tournament);

            return;
        }

        abort_if(
            (int) $user->id !== (int) $tournament->organizer_user_id,
            Response::HTTP_FORBIDDEN,
            'Only the organizer owner or an admin can delete this tournament.'
        );

        abort_if(
            ! $user->hasRole('organizer'),
            Response::HTTP_FORBIDDEN,
            'Only organizers or admins can delete tournaments.'
        );

        $this->ensureActiveOrganizerGrant($user);

        if (! $this->isOrganizerSafeStatus($tournament)) {
            throw ValidationException::withMessages([
                'status' => ['Only admins can delete tournaments that have already started or been finalized.'],
            ]);
        }

        $this->deleteTournament($tournament);
    }

    private function deleteTournament(Tournament $tournament): void
    {
        $bannerPath = $this->normalizeStoredPath($tournament->banner_path);
        $paymentProofPaths = TournamentPlayer::query()
            ->where('tournament_id', $tournament->id)
            ->pluck('payment_proof_path')
            ->filter(fn (mixed $path): bool => is_string($path) && trim($path) !== '')
            ->map(fn (mixed $path): string => trim((string) $path))
            ->unique()
            ->values()
            ->all();

        DB::transaction(function () use ($tournament): void {
            $tournament->delete();
        });

        $pathsToDelete = array_values(array_unique(array_filter([
            $bannerPath,
            ...$paymentProofPaths,
        ])));

        if ($pathsToDelete !== []) {
            Storage::disk('public')->delete($pathsToDelete);
        }
    }

    private function isAdmin(User $user): bool
    {
        return $user->hasRole('admin');
    }

    private function isOrganizerOwnerWithActiveGrant(User $user, Tournament $tournament): bool
    {
        return (int) $user->id === (int) $tournament->organizer_user_id
            && $user->hasRole('organizer')
            && $this->hasActiveOrganizerGrant($user);
    }

    private function hasActiveOrganizerGrant(User $user): bool
    {
        $grant = $user->organizerGrant()->first();
        $today = now()->startOfDay();

        return $grant !== null
            && $grant->status === 'active'
            && $grant->valid_until !== null
            && ! $grant->valid_until->lt($today);
    }

    private function ensureActiveOrganizerGrant(User $user): void
    {
        abort_if(
            ! $this->hasActiveOrganizerGrant($user),
            Response::HTTP_FORBIDDEN,
            'Organizer status is inactive or expired. Please re-apply as organizer.'
        );
    }

    private function isOrganizerSafeStatus(Tournament $tournament): bool
    {
        return in_array((string) $tournament->status, self::ORGANIZER_DELETABLE_STATUSES, true);
    }

    private function normalizeStoredPath(mixed $path): ?string
    {
        if (! is_string($path)) {
            return null;
        }

        $trimmed = trim($path);

        return $trimmed === '' ? null : $trimmed;
    }
}
