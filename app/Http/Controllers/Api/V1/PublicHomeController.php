<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Resources\Api\V1\PublicHomeFeedResource;
use App\Services\PublicHome\ListPublicHomeFeedService;

class PublicHomeController extends Controller
{
    public function __construct(
        private readonly ListPublicHomeFeedService $listPublicHomeFeedService,
    ) {}

    public function show(): PublicHomeFeedResource
    {
        return new PublicHomeFeedResource($this->listPublicHomeFeedService->handle());
    }
}
