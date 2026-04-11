<?php

namespace App\Services\Admin;

use App\Models\Announcement;
use App\Models\User;
use App\Services\Support\RichTextSanitizer;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;

class AdminAnnouncementService
{
    public function __construct(
        private readonly RichTextSanitizer $richTextSanitizer,
    ) {}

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
            'content' => $this->richTextSanitizer->sanitize($data['content']) ?? '',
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
        $updateData = collect($data)->only(['title', 'status', 'expires_at'])->toArray();

        if (array_key_exists('content', $data)) {
            $updateData['content'] = $this->richTextSanitizer->sanitize($data['content']) ?? '';
        }

        $announcement->update($updateData);

        return $announcement->fresh('author');
    }

    public function delete(Announcement $announcement): void
    {
        $announcement->delete();
    }
}
