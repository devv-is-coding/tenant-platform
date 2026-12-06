<?php

namespace App\Listeners;

use App\Services\Audit\SuspiciousActivityRecorder;
use Illuminate\Auth\Events\Failed;
use Laravel\Fortify\Fortify;

/**
 * Records every failed sign-in as suspicious activity (CP-12), on whichever
 * domain it happened (SuspiciousActivityRecorder). Only the address tried is
 * read from the credentials, never the password.
 */
class RecordFailedSignIns
{
    public function __construct(private SuspiciousActivityRecorder $suspicious) {}

    /**
     * Handle the event.
     */
    public function handle(Failed $event): void
    {
        $tried = $event->credentials[Fortify::username()] ?? null;

        $this->suspicious->failedSignIn(is_string($tried) ? $tried : null);
    }
}
