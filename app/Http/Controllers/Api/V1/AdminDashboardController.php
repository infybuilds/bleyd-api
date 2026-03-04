<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Resources\Api\V1\AdminOverviewResource;
use App\Models\OrganizerGrant;
use App\Models\Tournament;
use App\Models\TournamentRequest;
use App\Models\User;

class AdminDashboardController extends Controller
{
    public function overview(): AdminOverviewResource
    {
        $today = now()->toDateString();

        return new AdminOverviewResource([
            'users_total' => User::query()->count(),
            'tournaments_total' => Tournament::query()->count(),
            'organizer_requests_pending' => TournamentRequest::query()
                ->where('status', 'for_verification')
                ->count(),
            'organizer_grants_active' => OrganizerGrant::query()
                ->where('status', 'active')
                ->whereDate('valid_until', '>=', $today)
                ->count(),
        ]);
    }
}
