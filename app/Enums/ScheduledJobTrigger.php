<?php

namespace App\Enums;

/**
 * Backed by the `scheduled_job_runs.trigger` tinyint column: what started a
 * scheduled job's run.
 */
enum ScheduledJobTrigger: int
{
    case Manual = 1;
    case Automatic = 2;

    /**
     * Get the human-readable label for the trigger.
     */
    public function label(): string
    {
        return match ($this) {
            self::Manual => __('by hand'),
            self::Automatic => __('automatically'),
        };
    }
}
