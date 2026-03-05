<?php

namespace App\Http\Resources\Api\V1;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class TournamentResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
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
            'status' => $this->status,
            'starts_at' => $this->starts_at,
            'ends_at' => $this->ends_at,
            'max_players' => $this->max_players,
            'has_placement_matches' => $this->has_placement_matches,
            'placement_match_start' => $this->placement_match_start,
            'auto_assign_stations' => $this->auto_assign_stations,
            'region_id' => $this->region_id,
            'province_id' => $this->province_id,
            'city_id' => $this->city_id,
            'players_count' => $this->whenCounted('players'),
            'registration' => $this->whenLoaded('registration', function (): ?array {
                if (! $this->registration) {
                    return null;
                }

                return [
                    'registration_type' => $this->registration->registration_type,
                    'require_check_in' => $this->registration->require_check_in,
                    'check_in_admin_only' => $this->registration->check_in_admin_only,
                    'check_in_duration' => $this->registration->check_in_duration,
                ];
            }),
            'viewer_player' => $this->whenLoaded('viewerPlayer', function (): ?array {
                if (! $this->viewerPlayer) {
                    return null;
                }

                return [
                    'id' => $this->viewerPlayer->id,
                    'status' => $this->viewerPlayer->status,
                    'checked_in_at' => $this->viewerPlayer->checked_in_at,
                ];
            }),
            'organizer_user' => $this->whenLoaded('organizerUser', function (): ?array {
                if (! $this->organizerUser) {
                    return null;
                }

                return [
                    'id' => $this->organizerUser->id,
                    'name' => $this->organizerUser->name,
                    'first_name' => $this->organizerUser->first_name,
                    'last_name' => $this->organizerUser->last_name,
                    'gender' => $this->organizerUser->gender,
                    'username' => $this->organizerUser->username,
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
}
