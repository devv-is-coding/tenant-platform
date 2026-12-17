<?php

use App\Enums\ScheduledJob;
use App\Enums\ScheduledJobMode;
use App\Jobs\RunScheduledJob;
use App\Models\PlatformSetting;
use Illuminate\Support\Facades\Bus;
use Illuminate\Testing\TestResponse;

use function Pest\Laravel\postJson;

/**
 * Ping the platform the way the cron service does, with the bearer token given.
 */
function pingScheduledJobs(?string $token): TestResponse
{
    return postJson('http://localhost/api/scheduled-jobs/ping', [], $token === null ? [] : ['Authorization' => "Bearer {$token}"]);
}

test('the ping is off until a token is configured', function () {
    config(['services.scheduled_jobs.ping_token' => null]);
    Bus::fake();

    pingScheduledJobs('anything')->assertNotFound();

    Bus::assertNothingDispatched();
});

test('a ping without the right token is refused and queues nothing', function (?string $token) {
    config(['services.scheduled_jobs.ping_token' => 'the-secret']);
    PlatformSetting::put(ScheduledJobMode::SETTING, ScheduledJobMode::Automatic->value);
    Bus::fake();

    pingScheduledJobs($token)->assertUnauthorized();

    Bus::assertNothingDispatched();
})->with([
    'no token' => [null],
    'wrong token' => ['not-the-secret'],
]);

test('a ping with the token queues the jobs that are due on automatic, and none on manual', function (ScheduledJobMode $mode, array $queued) {
    config(['services.scheduled_jobs.ping_token' => 'the-secret']);
    PlatformSetting::put(ScheduledJobMode::SETTING, $mode->value);
    Bus::fake();

    pingScheduledJobs('the-secret')->assertOk()->assertExactJson(['mode' => $mode->value, 'queued' => $queued]);

    expect(Bus::dispatched(RunScheduledJob::class)->isNotEmpty())->toBe($queued !== []);
})->with([
    'automatic' => [ScheduledJobMode::Automatic, array_map(fn (ScheduledJob $job): string => $job->value, ScheduledJob::cases())],
    'manual' => [ScheduledJobMode::Manual, []],
]);
