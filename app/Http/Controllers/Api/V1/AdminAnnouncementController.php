<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\StoreAnnouncementRequest;
use App\Http\Requests\Api\V1\UpdateAnnouncementRequest;
use App\Http\Resources\Api\V1\AnnouncementResource;
use App\Models\Announcement;
use App\Services\Admin\AdminAnnouncementService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;

class AdminAnnouncementController extends Controller
{
    public function __construct(private readonly AdminAnnouncementService $announcementService) {}

    public function index(Request $request): AnonymousResourceCollection
    {
        $perPage = max(1, min((int) ($request->query('per_page', 25)), 100));

        return AnnouncementResource::collection(
            $this->announcementService->list($perPage)
        );
    }

    public function store(StoreAnnouncementRequest $request): AnnouncementResource
    {
        $announcement = $this->announcementService->create(
            $request->validated(),
            $request->user()
        );

        return (new AnnouncementResource($announcement->load('author')))
            ->additional(['message' => 'Announcement created.']);
    }

    public function show(Announcement $announcement): AnnouncementResource
    {
        return new AnnouncementResource($announcement->load('author'));
    }

    public function update(
        UpdateAnnouncementRequest $request,
        Announcement $announcement
    ): AnnouncementResource {
        $updated = $this->announcementService->update($announcement, $request->validated());

        return (new AnnouncementResource($updated))
            ->additional(['message' => 'Announcement updated.']);
    }

    public function destroy(Announcement $announcement): JsonResponse
    {
        $this->announcementService->delete($announcement);

        return response()->json(['message' => 'Announcement deleted.']);
    }
}
