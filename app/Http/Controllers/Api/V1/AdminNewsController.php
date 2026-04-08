<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\StoreNewsArticleRequest;
use App\Http\Requests\Api\V1\UpdateNewsArticleRequest;
use App\Http\Resources\Api\V1\NewsArticleResource;
use App\Models\NewsArticle;
use App\Services\Admin\AdminNewsService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;

class AdminNewsController extends Controller
{
    public function __construct(private readonly AdminNewsService $newsService) {}

    public function index(Request $request): AnonymousResourceCollection
    {
        $perPage = max(1, min((int) ($request->query('per_page', 25)), 100));

        return NewsArticleResource::collection(
            $this->newsService->list($perPage)
        );
    }

    public function store(StoreNewsArticleRequest $request): NewsArticleResource
    {
        $article = $this->newsService->create(
            $request->validated(),
            $request->user()
        );

        return (new NewsArticleResource($article->load('author')))
            ->additional(['message' => 'News article created.']);
    }

    public function show(NewsArticle $newsArticle): NewsArticleResource
    {
        return new NewsArticleResource($newsArticle->load('author'));
    }

    public function update(
        UpdateNewsArticleRequest $request,
        NewsArticle $newsArticle
    ): NewsArticleResource {
        $updated = $this->newsService->update($newsArticle, $request->validated());

        return (new NewsArticleResource($updated))
            ->additional(['message' => 'News article updated.']);
    }

    public function destroy(NewsArticle $newsArticle): JsonResponse
    {
        $this->newsService->delete($newsArticle);

        return response()->json(['message' => 'News article deleted.']);
    }
}
