<?php

namespace App\Http\Controllers;

use App\Enums\ScheduledJob;
use App\Services\Scheduling\ScheduledJobRunner;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class ScheduledJobsPingController extends Controller
{
    /**
     * Wake the app from outside and queue the scheduled jobs that are due,
     * when they run automatically: for a free cron service, while the
     * hosting's own scheduler is off.
     *
     * Off (404) until a token is configured; any other caller is refused
     * (401). The token comes as a bearer token, never in the address, so it
     * stays out of access logs.
     */
    public function __invoke(Request $request, ScheduledJobRunner $runner): JsonResponse
    {
        $token = (string) config('services.scheduled_jobs.ping_token');

        abort_if($token === '', 404);
        abort_unless(hash_equals($token, (string) $request->bearerToken()), 401);

        return response()->json([
            'mode' => $runner->mode()->value,
            'queued' => array_map(fn (ScheduledJob $job): string => $job->value, $runner->queueDue(now())),
        ]);
    }
}
