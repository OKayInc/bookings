<?php

namespace App\Jobs;

use App\Domain\Staffing\StaffingService;
use App\Models\StaffingRequest;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

class ProcessStaffingRequest implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;
    public function __construct(public readonly string $requestUuid) { $this->afterCommit(); }
    public function backoff(): array { return [30, 120, 300]; }
    public function handle(StaffingService $service): void
    {
        $request = StaffingRequest::query()->whereUuid($this->requestUuid)->first();
        if ($request !== null) { $service->process($request); }
    }
}
