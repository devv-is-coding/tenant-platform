<?php

namespace App\Enums;

/**
 * How the platform's scheduled jobs run, as the super admin chose on the
 * dashboard. Stored in `platform_settings` under ScheduledJobMode::SETTING.
 */
enum ScheduledJobMode: string
{
    /**
     * The `platform_settings` key the mode is stored under.
     */
    public const SETTING = 'scheduled_jobs.mode';

    /**
     * Only when the super admin presses Run now.
     */
    case Manual = 'manual';

    /**
     * Whenever something wakes the app (the scheduler, or the daily ping),
     * each job that is due runs.
     */
    case Automatic = 'automatic';

    /**
     * Get the human-readable label for the mode.
     */
    public function label(): string
    {
        return match ($this) {
            self::Manual => __('Manual'),
            self::Automatic => __('Automatic'),
        };
    }
}
