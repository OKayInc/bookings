<?php

namespace App\Console\Commands;

use App\Domain\Staffing\StaffingService;
use Illuminate\Console\Command;

class ProcessStaffingRequestsCommand extends Command
{
    protected $signature = 'appointments:process-staffing';
    protected $description = 'Expire staffing invitations and invite the next eligible on-demand group members';
    public function handle(StaffingService $service): int
    {
        $this->info('Processed '.$service->processPending().' staffing requests.');

        return self::SUCCESS;
    }
}
