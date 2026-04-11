<?php

namespace App\Services\Admin;

use App\Models\NewsArticle;
use App\Models\User;
use App\Services\Support\RichTextSanitizer;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\Storage;

class AdminNewsService
{
    public function __construct(
        private readonly RichTextSanitizer $richTextSanitizer,
    ) {}

    public function list(int $perPage = 25): LengthAwarePaginator
    {
        return NewsArticle::query()
            ->with('author')
            ->orderByDesc('id')
            ->paginate($perPage);
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public function create(array $data, User $author): NewsArticle
    {
        $picturePath = null;

        if (isset($data['picture'])) {
            $picturePath = $data['picture']->store('news', 'public');
        }

        return NewsArticle::create([
            'title' => $data['title'],
            'summary' => $data['summary'],
            'description' => $this->richTextSanitizer->sanitize($data['description'] ?? null),
            'picture' => $picturePath,
            'status' => $data['status'] ?? 'active',
            'author_user_id' => $author->id,
            'expires_at' => $data['expires_at'] ?? null,
        ]);
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public function update(NewsArticle $article, array $data): NewsArticle
    {
        $updateData = collect($data)->only([
            'title', 'summary', 'status', 'expires_at',
        ])->toArray();

        if (array_key_exists('description', $data)) {
            $updateData['description'] = $this->richTextSanitizer->sanitize($data['description']);
        }

        if (isset($data['picture'])) {
            if ($article->picture) {
                Storage::disk('public')->delete($article->picture);
            }

            $updateData['picture'] = $data['picture']->store('news', 'public');
        }

        $article->update($updateData);

        return $article->fresh('author');
    }

    public function delete(NewsArticle $article): void
    {
        if ($article->picture) {
            Storage::disk('public')->delete($article->picture);
        }

        $article->delete();
    }
}
