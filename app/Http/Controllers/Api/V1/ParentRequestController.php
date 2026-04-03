<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\IndexParentRequestsRequest;
use App\Http\Requests\Api\V1\ReviewParentRequestRequest;
use App\Http\Requests\Api\V1\StoreParentRequestRequest;
use App\Http\Resources\Api\V1\ParentRequestResource;
use App\Models\ParentRequest;
use App\Services\Parent\ParentRequestService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Http\Response;

class ParentRequestController extends Controller
{
    public function __construct(
        private readonly ParentRequestService $parentRequestService
    ) {}

    public function index(IndexParentRequestsRequest $request): AnonymousResourceCollection
    {
        $actor = $request->user();
        abort_if(! $actor, Response::HTTP_UNAUTHORIZED);

        $requests = $this->parentRequestService
            ->paginateForReviewer($actor, $request->validated())
            ->appends($request->query());

        return ParentRequestResource::collection($requests);
    }

    public function store(StoreParentRequestRequest $request): JsonResponse
    {
        $actor = $request->user();
        abort_if(! $actor, Response::HTTP_UNAUTHORIZED);

        $parentRequest = $this->parentRequestService->createForUser(
            $actor,
            $request->validated(),
            $request->file('id_front_image'),
            $request->file('id_back_image')
        );

        return (new ParentRequestResource($parentRequest))
            ->response()
            ->setStatusCode(Response::HTTP_CREATED);
    }

    public function review(
        ReviewParentRequestRequest $request,
        ParentRequest $parentRequest
    ): ParentRequestResource {
        $actor = $request->user();
        abort_if(! $actor, Response::HTTP_UNAUTHORIZED);

        return new ParentRequestResource(
            $this->parentRequestService->review(
                $actor,
                $parentRequest,
                (string) $request->validated('status')
            )
        );
    }

    public function cancel(Request $request, ParentRequest $parentRequest): ParentRequestResource
    {
        $actor = $request->user();
        abort_if(! $actor, Response::HTTP_UNAUTHORIZED);

        return new ParentRequestResource($this->parentRequestService->cancel($actor, $parentRequest));
    }
}
