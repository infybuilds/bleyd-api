<?php

namespace App\Http\Resources\Api\V1;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class TournamentPlayerResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'tournament_id' => $this->tournament_id,
            'user_id' => $this->user_id,
            'category_id' => $this->category_id,
            'group_id' => $this->group_id,
            'seed' => $this->seed,
            'status' => $this->status,
            'wins' => $this->wins,
            'losses' => $this->losses,
            'draws' => $this->draws,
            'column_num' => $this->column_num,
            'table_order' => $this->table_order,
            'group_number' => $this->group_number,
            'final_rank' => $this->final_rank,
            'eliminated' => $this->eliminated,
            'bracket' => $this->bracket,
            'double_mode' => $this->double_mode,
            'double_win' => $this->double_win,
            'double_lose' => $this->double_lose,
            'score' => $this->score,
            'checked_in_at' => $this->checked_in_at,
            'checked_in_by' => $this->checked_in_by,
            'payment_proof_path' => $this->payment_proof_path,
            'user' => $this->whenLoaded('user', function (): ?array {
                if (! $this->user) {
                    return null;
                }

                return [
                    'id' => $this->user->id,
                    'name' => $this->user->name,
                    'first_name' => $this->user->first_name,
                    'last_name' => $this->user->last_name,
                    'gender' => $this->user->gender,
                    'username' => $this->user->username,
                    'email' => $this->user->email,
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
            'checked_in_by_user' => $this->whenLoaded('checkedInByUser', function (): ?array {
                if (! $this->checkedInByUser) {
                    return null;
                }

                return [
                    'id' => $this->checkedInByUser->id,
                    'name' => $this->checkedInByUser->name,
                    'first_name' => $this->checkedInByUser->first_name,
                    'last_name' => $this->checkedInByUser->last_name,
                    'gender' => $this->checkedInByUser->gender,
                    'username' => $this->checkedInByUser->username,
                    'email' => $this->checkedInByUser->email,
                ];
            }),
            'created_at' => $this->created_at,
            'updated_at' => $this->updated_at,
        ];
    }
}
