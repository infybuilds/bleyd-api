<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\StoreSponsorRequest;
use App\Http\Requests\Api\V1\UpdateSponsorRequest;
use App\Http\Resources\Api\V1\SponsorResource;
use App\Models\Sponsor;
use App\Services\Admin\AdminSponsorService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;

class AdminSponsorController extends Controller
{
    public function __construct(private readonly AdminSponsorService $sponsorService) {}

    public function index(Request $request): AnonymousResourceCollection
    {
        $perPage = max(1, min((int) ($request->query('per_page', 25)), 100));

        return SponsorResource::collection(
            $this->sponsorService->list($perPage)
        );
    }

    public function store(StoreSponsorRequest $request): SponsorResource
    {
        $sponsor = $this->sponsorService->create($request->validated());

        return (new SponsorResource($sponsor))
            ->additional(['message' => 'Sponsor created.']);
    }

    public function show(Sponsor $sponsor): SponsorResource
    {
        return new SponsorResource($sponsor);
    }

    public function update(
        UpdateSponsorRequest $request,
        Sponsor $sponsor
    ): SponsorResource {
        $updated = $this->sponsorService->update($sponsor, $request->validated());

        return (new SponsorResource($updated))
            ->additional(['message' => 'Sponsor updated.']);
    }

    public function destroy(Sponsor $sponsor): JsonResponse
    {
        $this->sponsorService->delete($sponsor);

        return response()->json(['message' => 'Sponsor deleted.']);
    }
}
