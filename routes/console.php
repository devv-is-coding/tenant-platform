<?php

use App\Services\Scheduling\ScheduledJobRunner;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

// Every minute, queue the scheduled jobs that are due (ScheduledJob::isDue()),
// while the super admin's dashboard has them on Automatic; on Manual, nothing
// runs until Run now is pressed. The daily ping does the same while the
// hosting's scheduler is off (ScheduledJobsPingController). onOneServer():
// with more than one scheduler running, only the first to take the lock in the
// shared cache queues them.
Schedule::call(fn (ScheduledJobRunner $runner): array => $runner->queueDue(now()))
    ->everyMinute()
    ->name('scheduled-jobs:queue-due')
    ->withoutOverlapping()
    ->onOneServer();
