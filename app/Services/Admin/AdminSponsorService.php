<?php

namespace App\Services\Admin;

use App\Models\Sponsor;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\Storage;

class AdminSponsorService
{
    public function list(int $perPage = 25): LengthAwarePaginator
    {
        return Sponsor::query()
            ->orderByDesc('id')
            ->paginate($perPage);
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public function create(array $data): Sponsor
    {
        $picturePath = null;

        if (isset($data['picture'])) {
            $picturePath = $data['picture']->store('sponsors', 'public');
        }

        return Sponsor::create([
            'name' => $data['name'],
            'description' => $data['description'],
            'picture' => $picturePath,
            'status' => $data['status'] ?? 'active',
        ]);
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public function update(Sponsor $sponsor, array $data): Sponsor
    {
        $updateData = collect($data)->only([
            'name', 'description', 'status',
        ])->toArray();

        if (isset($data['picture'])) {
            if ($sponsor->picture) {
                Storage::disk('public')->delete($sponsor->picture);
            }

            $updateData['picture'] = $data['picture']->store('sponsors', 'public');
        }

        $sponsor->update($updateData);

        return $sponsor->fresh();
    }

    public function delete(Sponsor $sponsor): void
    {
        if ($sponsor->picture) {
            Storage::disk('public')->delete($sponsor->picture);
        }

        $sponsor->delete();
    }
}
