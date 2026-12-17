<?php

namespace App\Jobs;

use App\Enums\ScheduledJob;
use App\Enums\ScheduledJobTrigger;
use App\Services\Scheduling\ScheduledJobRunner;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * One scheduled job run automatically, on the queue
 * (ScheduledJobRunner::queueDue()).
 */
class RunScheduledJob implements ShouldQueue
{
    use Queueable;

    /**
     * Run once: a failure is recorded on the job's latest run, and the job is
     * due again on the next wake.
     */
    public int $tries = 1;

    public function __construct(public ScheduledJob $scheduledJob) {}

    /**
     * Execute the job.
     */
    public function handle(ScheduledJobRunner $runner): void
    {
        $runner->run($this->scheduledJob, ScheduledJobTrigger::Automatic);
    }
}
