<?php

namespace App\Services\Scheduling;

use App\Enums\AuditAction;
use App\Enums\ScheduledJob;
use App\Enums\ScheduledJobMode;
use App\Enums\ScheduledJobTrigger;
use App\Jobs\RunScheduledJob;
use App\Models\PlatformSetting;
use App\Models\ScheduledJobRun;
use App\Models\User;
use App\Services\Audit\AuditRecorder;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Str;
use Throwable;

/**
 * Runs the platform's scheduled jobs (ScheduledJob) the same way however they
 * are started: by the super admin's Run now, or automatically when the
 * scheduler or the daily ping wakes the app (ScheduledJobMode). Every run is
 * recorded as its job's latest (ScheduledJobRun).
 */
class ScheduledJobRunner
{
    /**
     * The guard nobody is signed in to (config/auth.php). A job runs under it,
     * as it would on the scheduler: a super admin who pressed Run now does not
     * act inside the agencies the job works in.
     */
    public const NOBODY_GUARD = 'nobody';

    public function __construct(private AuditRecorder $auditRecorder) {}

    /**
     * Get how the jobs run now: by hand until the super admin chooses
     * otherwise.
     */
    public function mode(): ScheduledJobMode
    {
        return ScheduledJobMode::tryFrom((string) PlatformSetting::valueOf(ScheduledJobMode::SETTING)) ?? ScheduledJobMode::Manual;
    }

    /**
     * Choose how the jobs run, in the platform's audit log.
     */
    public function setMode(ScheduledJobMode $mode, User $actor): void
    {
        $previous = $this->mode();

        if ($previous === $mode) {
            return;
        }

        PlatformSetting::put(ScheduledJobMode::SETTING, $mode->value, $actor);

        $this->auditRecorder->recordPlatformEvent(
            AuditAction::ScheduledJobsModeChanged,
            $actor,
            description: $mode === ScheduledJobMode::Automatic ? __('Scheduled jobs now run automatically.') : __('Scheduled jobs now run only by hand.'),
            changes: ['mode' => ['old' => $previous->value, 'new' => $mode->value]],
        );
    }

    /**
     * Run the job now and record it as its latest run.
     *
     * A command that throws is recorded as failed with the error's message,
     * and reported, rather than breaking the page or queue that started it.
     */
    public function run(ScheduledJob $job, ScheduledJobTrigger $trigger, ?User $ranBy = null): ScheduledJobRun
    {
        $guard = Auth::getDefaultDriver();
        Auth::shouldUse(self::NOBODY_GUARD);

        try {
            $exitCode = $this->callKeepingItsOutput($job);
            $summary = Str::squish(Str::after(Artisan::output(), 'INFO'));
        } catch (Throwable $error) {
            report($error);
            $exitCode = 1;
            $summary = $error->getMessage();
        } finally {
            Auth::shouldUse($guard);
        }

        $run = ScheduledJobRun::withTrashed()->firstOrNew(['command' => $job]);
        $run->fill([
            'trigger' => $trigger,
            'exit_code' => $exitCode,
            'summary' => Str::limit($summary, 497),
            'finished_at' => now(),
            'ran_by' => $ranBy?->id,
        ]);
        $run->deleted_at = null;
        $run->save();

        return $run;
    }

    /**
     * Queue every job that is due, in order, when the jobs run automatically:
     * what the scheduler and the daily ping call each time they wake the app.
     *
     * @return list<ScheduledJob> the jobs queued, none when they run by hand
     */
    public function queueDue(CarbonInterface $now): array
    {
        if ($this->mode() !== ScheduledJobMode::Automatic) {
            return [];
        }

        $lastRuns = ScheduledJobRun::query()->get()->keyBy(fn (ScheduledJobRun $run): string => $run->command->value);

        $due = array_values(array_filter(
            ScheduledJob::cases(),
            fn (ScheduledJob $job): bool => $job->isDue($lastRuns->get($job->value)?->finished_at, $now),
        ));

        // One chain, so the invoices are issued before saved cards are charged.
        if ($due !== []) {
            Bus::chain(array_map(fn (ScheduledJob $job): RunScheduledJob => new RunScheduledJob($job), $due))->dispatch();
        }

        return $due;
    }

    /**
     * Call the job's command asking for its output, so what it prints is kept
     * as the run's summary even inside a worker started with --quiet: Symfony
     * Console keeps a process's verbosity in SHELL_VERBOSITY and applies it to
     * every command called later in it, which left the summary empty on
     * Laravel Cloud's queue. An explicit option outranks it, and Symfony puts
     * the worker's own verbosity back once the command returns. No job prints
     * more when verbose.
     */
    private function callKeepingItsOutput(ScheduledJob $job): int
    {
        return Artisan::call($job->value, ['--verbose' => true]);
    }
}
