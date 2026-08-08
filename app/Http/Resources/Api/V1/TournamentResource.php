<?php

namespace App\Http\Resources\Api\V1;

use App\Models\PlayerProfile;
use App\Models\User;
use App\Services\Auth\ActivePlayerProfileResolver;
use App\Services\Tournament\DeleteTournamentService;
use App\Services\Tournament\SwissRoundsConfigService;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Support\Facades\Storage;

class TournamentResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $viewer = $request->user('sanctum') ?? $request->user();
        // A child profile acting on behalf of a parent-organizer is a normal
        // player: it must not inherit organizer ownership/controls (PRD-44).
        $viewerActingAsChild = $this->viewerIsActingAsChild($request, $viewer);
        $isOrganizerOwner = $viewer
            && ! $viewerActingAsChild
            && (int) $viewer->id === (int) $this->organizer_user_id;
        $registration = $this->relationLoaded('registration') ? $this->registration : null;
        $viewerPlayer = $this->relationLoaded('viewerPlayer') ? $this->viewerPlayer : null;

        $viewerStatus = is_string($viewerPlayer?->status)
            ? strtolower(trim($viewerPlayer->status))
            : '';
        $requiresCheckIn = (bool) ($registration?->require_check_in ?? false);
        $checkInAdminOnly = (bool) ($registration?->check_in_admin_only ?? false);
        $viewerCheckedIn = $viewerPlayer?->checked_in_at !== null;
        $swissConfig = $this->shouldExposeSwissSettings()
            ? app(SwissRoundsConfigService::class)->resolve($this->resource)
            : null;

        $viewerCanOpen = (bool) (
            $isOrganizerOwner
            || (
                $viewerStatus === 'active'
                && (! $requiresCheckIn || $viewerCheckedIn)
            )
        );

        $viewerRequiresCheckIn = (bool) (
            ! $isOrganizerOwner
            && $viewerPlayer !== null
            && $requiresCheckIn
            && ! $viewerCheckedIn
        );

        $viewerWaitingForAdminCheckIn = (bool) (
            $viewerRequiresCheckIn
            && $checkInAdminOnly
            && in_array($viewerStatus, ['pending', 'active'], true)
        );
        $viewerCanDelete = ! $viewerActingAsChild
            && app(DeleteTournamentService::class)->canDelete($viewer, $this->resource);
        $viewerCanAccessPrivateContent = $this->visibility !== 'private'
            || $isOrganizerOwner
            || ($viewer instanceof User && $viewer->hasAnyRole(['admin', 'moderator']))
            || in_array($viewerStatus, ['pending', 'active'], true);

        return [
            'id' => $this->id,
            'organizer_user_id' => $this->organizer_user_id,
            'category_id' => $this->category_id,
            'type_id' => $this->type_id,
            'format_id' => $this->format_id,
            'winner_player_id' => $this->winner_player_id,
            'title' => $this->title,
            'slug' => $this->slug,
            'summary' => $this->summary,
            'description' => $this->description,
            'banner_path' => $this->banner_path,
            'banner_url' => $this->bannerUrl($this->banner_path),
            'status' => $this->status,
            'visibility' => $this->visibility,
            'starts_at' => $this->starts_at,
            'ends_at' => $this->ends_at,
            'max_players' => $this->max_players,
            'has_placement_matches' => $this->has_placement_matches,
            'placement_match_start' => $this->placement_match_start,
            'auto_assign_stations' => $this->auto_assign_stations,
            'region_id' => $this->region_id,
            'province_id' => $this->province_id,
            'city_id' => $this->city_id,
            'city' => $this->whenLoaded('city', fn () => ['name' => $this->city?->name]),
            'players_count' => $this->whenCounted('players'),
            'registration' => $this->whenLoaded('registration', function (): ?array {
                if (! $this->registration) {
                    return null;
                }

                return [
                    'registration_type' => $this->registration->registration_type,
                    'fee_type' => $this->registration->fee_type,
                    'fee_amount' => $this->registration->fee_amount,
                    'require_payment' => $this->registration->require_payment,
                    'require_check_in' => $this->registration->require_check_in,
                    'check_in_admin_only' => $this->registration->check_in_admin_only,
                    'check_in_duration' => $this->registration->check_in_duration,
                    'is_tentative' => $this->registration->is_tentative,
                ];
            }),
            'swiss_settings' => $this->when(
                $swissConfig !== null,
                fn (): array => [
                    'total_rounds' => $swissConfig['total_rounds'],
                    'initial_total_rounds' => $swissConfig['initial_total_rounds'],
                    'minimum_total_rounds' => $swissConfig['minimum_total_rounds'],
                    'maximum_total_rounds' => $swissConfig['maximum_total_rounds'],
                    'locked_minimum_total_rounds' => $swissConfig['locked_minimum_total_rounds'],
                ]
            ),
            'double_stage_settings' => $this->when(
                $this->shouldExposeDoubleStageSettings(),
                function (): ?array {
                    if (! $this->doubleStageSettings) {
                        return null;
                    }

                    $groupStageFormat = $this->doubleStageSettings->relationLoaded('groupStageFormat')
                        ? $this->doubleStageSettings->groupStageFormat
                        : null;

                    return [
                        'group_stage_format' => $groupStageFormat
                            ? [
                                'id' => $groupStageFormat->id,
                                'name' => $groupStageFormat->name,
                            ]
                            : null,
                    ];
                }
            ),
            'viewer_can_open' => $viewerCanOpen,
            'viewer_can_access_private_content' => $viewerCanAccessPrivateContent,
            'viewer_can_delete' => $viewerCanDelete,
            'viewer_requires_check_in' => $viewerRequiresCheckIn,
            'viewer_waiting_for_admin_check_in' => $viewerWaitingForAdminCheckIn,
            'viewer_player' => $this->whenLoaded('viewerPlayer', function (): ?array {
                if (! $this->viewerPlayer) {
                    return null;
                }

                return [
                    'id' => $this->viewerPlayer->id,
                    'status' => $this->viewerPlayer->status,
                    'checked_in_at' => $this->viewerPlayer->checked_in_at,
                    // PRD-28: let the viewer see their own withdrawal-request state.
                    'withdrawal_status' => $this->viewerPlayer->withdrawal_status ?? 'none',
                ];
            }),
            'organizer_user' => $this->whenLoaded('organizerUser', function (): ?array {
                if (! $this->organizerUser) {
                    return null;
                }

                return [
                    'id' => $this->organizerUser->id,
                    'blader_name' => $this->organizerUser->blader_name,
                    'first_name' => $this->organizerUser->first_name,
                    'last_name' => $this->organizerUser->last_name,
                    'gender' => $this->organizerUser->gender,
                    'email' => $this->organizerUser->email,
                ];
            }),
            'category' => $this->whenLoaded('category', function (): ?array {
                if (! $this->category) {
                    return null;
                }

                return [
                    'id' => $this->category->id,
                    'name' => $this->category->name,
                    'status' => $this->category->status,
                ];
            }),
            'type' => $this->whenLoaded('type', function (): ?array {
                if (! $this->type) {
                    return null;
                }

                return [
                    'id' => $this->type->id,
                    'name' => $this->type->name,
                ];
            }),
            'format' => $this->whenLoaded('format', function (): ?array {
                if (! $this->format) {
                    return null;
                }

                return [
                    'id' => $this->format->id,
                    'name' => $this->format->name,
                ];
            }),
            'created_at' => $this->created_at,
            'updated_at' => $this->updated_at,
        ];
    }

    /**
     * Whether the request is acting under a child player profile (via the
     * X-Active-Player-Profile header). Memoized per request so list endpoints
     * resolve it once rather than per tournament row.
     */
    private function viewerIsActingAsChild(Request $request, ?Authenticatable $viewer): bool
    {
        if (! $viewer) {
            return false;
        }

        if ($request->attributes->has('viewer_acting_as_child')) {
            return (bool) $request->attributes->get('viewer_acting_as_child');
        }

        $headerId = $request->header(ActivePlayerProfileResolver::HEADER_NAME);
        $isChild = false;

        if (is_numeric($headerId) && (int) $headerId > 0) {
            $isChild = PlayerProfile::query()
                ->where('owner_user_id', $viewer->getAuthIdentifier())
                ->whereKey((int) $headerId)
                ->value('kind') === 'child';
        }

        $request->attributes->set('viewer_acting_as_child', $isChild);

        return $isChild;
    }

    private function bannerUrl(?string $path): ?string
    {
        if (! is_string($path) || trim($path) === '') {
            return null;
        }

        return Storage::disk('public')->url($path);
    }

    private function shouldExposeSwissSettings(): bool
    {
        if (! $this->relationLoaded('swissSettings')) {
            return false;
        }

        if ($this->swissSettings !== null) {
            return true;
        }

        if ($this->relationLoaded('format')) {
            $formatName = is_string($this->format?->name) ? strtolower(trim($this->format->name)) : null;

            // Only expose for pure swiss without settings; double_stage only when settings actually exist
            return $formatName === 'swiss';
        }

        return false;
    }

    private function shouldExposeDoubleStageSettings(): bool
    {
        if (! $this->relationLoaded('doubleStageSettings')) {
            return false;
        }

        if ($this->doubleStageSettings !== null) {
            return true;
        }

        if ($this->relationLoaded('type')) {
            $typeName = is_string($this->type?->name) ? strtolower(trim($this->type->name)) : null;

            return $typeName === 'double_stage';
        }

        return false;
    }
}
