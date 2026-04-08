<?php

namespace App\Services\Admin;

use App\Models\Announcement;
use App\Models\User;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;

class AdminAnnouncementService
{
    public function list(int $perPage = 25): LengthAwarePaginator
    {
        return Announcement::query()
            ->with('author')
            ->orderByDesc('id')
            ->paginate($perPage);
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public function create(array $data, User $author): Announcement
    {
        return Announcement::create([
            'title' => $data['title'],
            'content' => $data['content'],
            'status' => $data['status'] ?? 'active',
            'author_user_id' => $author->id,
            'expires_at' => $data['expires_at'] ?? null,
        ]);
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public function update(Announcement $announcement, array $data): Announcement
    {
        $announcement->update(
            collect($data)->only(['title', 'content', 'status', 'expires_at'])->toArray()
        );

        return $announcement->fresh('author');
    }

    public function delete(Announcement $announcement): void
    {
        $announcement->delete();
    }
}
