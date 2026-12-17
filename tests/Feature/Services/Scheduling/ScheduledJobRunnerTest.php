<?php

use App\Enums\ScheduledJob;
use App\Enums\ScheduledJobMode;
use App\Enums\ScheduledJobTrigger;
use App\Jobs\RunScheduledJob;
use App\Models\PlatformSetting;
use App\Models\ScheduledJobRun;
use App\Models\User;
use App\Services\Scheduling\ScheduledJobRunner;
use Illuminate\Support\Facades\Bus;

use function Pest\Laravel\travelTo;

test('on manual, nothing is queued however long the jobs have waited', function () {
    Bus::fake();

    expect(app(ScheduledJobRunner::class)->queueDue(now()))->toBe([]);

    Bus::assertNothingDispatched();
});

test('on automatic, the jobs due are queued in order: a daily job once a day, releasing holds every time', function () {
    Bus::fake();
    travelTo('2026-12-17 10:00:00');
    PlatformSetting::put(ScheduledJobMode::SETTING, ScheduledJobMode::Automatic->value);
    ScheduledJobRun::factory()->create(['command' => ScheduledJob::ReleaseExpiredBookings, 'finished_at' => '2026-12-17 09:59:00']);
    ScheduledJobRun::factory()->create(['command' => ScheduledJob::IssueSubscriptionInvoices, 'finished_at' => '2026-12-17 00:05:00']);
    ScheduledJobRun::factory()->create(['command' => ScheduledJob::PruneAuditEvents, 'finished_at' => '2026-12-16 23:59:00']);

    $queued = app(ScheduledJobRunner::class)->queueDue(now());

    $expected = [ScheduledJob::ReleaseExpiredBookings, ScheduledJob::CompleteFinishedBookings, ScheduledJob::ChargeInvoicesAutomatically, ScheduledJob::PruneAuditEvents];
    expect($queued)->toBe($expected);
    Bus::assertChained(array_map(fn (ScheduledJob $job): RunScheduledJob => new RunScheduledJob($job), $expected));
});

test('a run is kept as its job\'s latest, replacing the one before, with who ran it and what it did', function () {
    $superAdmin = User::factory()->superAdmin()->create();
    $runner = app(ScheduledJobRunner::class);

    $runner->run(ScheduledJob::PruneAuditEvents, ScheduledJobTrigger::Manual, $superAdmin);
    $first = ScheduledJobRun::query()->sole();
    $runner->run(ScheduledJob::PruneAuditEvents, ScheduledJobTrigger::Automatic);

    $latest = ScheduledJobRun::query()->sole();
    expect([$first->trigger, $first->ran_by, $first->exit_code, $first->summary])
        ->toBe([ScheduledJobTrigger::Manual, $superAdmin->id, 0, 'Soft-deleted 0 audit event(s); deleted 0 for good.'])
        ->and([$latest->id, $latest->trigger, $latest->ran_by])->toBe([$first->id, ScheduledJobTrigger::Automatic, null]);
});

test('a run inside a worker started with --quiet still records what the job did, and leaves the worker quiet', function () {
    // What Symfony Console does for a process started with --quiet: every later command call inherits it.
    putenv('SHELL_VERBOSITY=-1');
    $_ENV['SHELL_VERBOSITY'] = $_SERVER['SHELL_VERBOSITY'] = -1;

    try {
        app(ScheduledJobRunner::class)->run(ScheduledJob::PruneAuditEvents, ScheduledJobTrigger::Automatic);
        $verbosityAfterwards = getenv('SHELL_VERBOSITY');
    } finally {
        putenv('SHELL_VERBOSITY');
        unset($_ENV['SHELL_VERBOSITY'], $_SERVER['SHELL_VERBOSITY']);
    }

    expect(ScheduledJobRun::query()->sole()->summary)->toBe('Soft-deleted 0 audit event(s); deleted 0 for good.')
        ->and($verbosityAfterwards)->toBe('-1');
});
