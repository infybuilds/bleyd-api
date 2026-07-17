<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\UpdateAdminOrganizerGrantRequest;
use App\Http\Resources\Api\V1\AdminOrganizerGrantResource;
use App\Models\OrganizerGrant;
use App\Services\Auth\OrganizerGrantService;
use Illuminate\Http\Request;

class AdminOrganizerGrantController extends Controller
{
    public function __construct(
        private readonly OrganizerGrantService $organizerGrantService,
    ) {}

    public function revoke(Request $request, OrganizerGrant $organizerGrant): AdminOrganizerGrantResource
    {
        return new AdminOrganizerGrantResource(
            $this->organizerGrantService->revoke($organizerGrant)
        );
    }

    public function reactivate(Request $request, OrganizerGrant $organizerGrant): AdminOrganizerGrantResource
    {
        $validUntil = $request->filled('valid_until')
            ? (string) $request->input('valid_until')
            : null;

        return new AdminOrganizerGrantResource(
            $this->organizerGrantService->reactivate($organizerGrant, $validUntil)
        );
    }

    public function update(
        UpdateAdminOrganizerGrantRequest $request,
        OrganizerGrant $organizerGrant
    ): AdminOrganizerGrantResource {
        return new AdminOrganizerGrantResource(
            $this->organizerGrantService->adjust($organizerGrant, $request->validated())
        );
    }
}
