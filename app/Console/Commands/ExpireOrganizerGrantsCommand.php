<?php

namespace App\Console\Commands;

use App\Services\Auth\ExpireOrganizerGrantsService;
use Illuminate\Console\Command;

class ExpireOrganizerGrantsCommand extends Command
{
    protected $signature = 'organizer-grants:expire';

    protected $description = 'Downgrade organizers whose grant has lapsed (PRD-05): mark the grant inactive and remove the organizer role.';

    public function handle(ExpireOrganizerGrantsService $service): int
    {
        $downgraded = $service->execute();

        $this->info("Downgraded {$downgraded} lapsed organizer grant(s).");

        return self::SUCCESS;
    }
}
