<?php

namespace App\Services\Fulfilment;

use Carbon\CarbonImmutable;

/**
 * What a scanned tour stop code says: the stop, and the time the guide set
 * for it, which the check-in is recorded at. A group heading somewhere with
 * no signal scans before it goes, so the scan's own time would be wrong.
 */
final readonly class StopCode
{
    /**
     * Create a new class instance.
     */
    public function __construct(public int $stopId, public CarbonImmutable $stopTime) {}
}
