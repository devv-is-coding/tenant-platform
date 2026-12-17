<?php

namespace App\Enums;

use Carbon\CarbonInterface;

/**
 * The platform's scheduled jobs, each backed by its Artisan command, and only
 * these: a value that is not a case is never run. ScheduledJobRunner runs them,
 * by hand from the super admin's dashboard, or automatically when the
 * scheduler (routes/console.php) or the daily ping wakes the app.
 */
enum ScheduledJob: string
{
    case ReleaseExpiredBookings = 'bookings:release-expired';
    case CompleteFinishedBookings = 'bookings:complete-finished';
    case IssueSubscriptionInvoices = 'subscriptions:issue-invoices';
    case ChargeInvoicesAutomatically = 'subscriptions:auto-charge';
    case PruneAuditEvents = 'audit:prune';

    /**
     * Get the human-readable name of the job.
     */
    public function label(): string
    {
        return match ($this) {
            self::ReleaseExpiredBookings => __('Release expired holds'),
            self::CompleteFinishedBookings => __('Complete finished bookings'),
            self::IssueSubscriptionInvoices => __('Issue subscription invoices'),
            self::ChargeInvoicesAutomatically => __('Charge saved cards'),
            self::PruneAuditEvents => __('Prune the audit logs'),
        };
    }

    /**
     * Get what the job does, in one line.
     */
    public function description(): string
    {
        return match ($this) {
            self::ReleaseExpiredBookings => __('Frees the units of bookings left unconfirmed and unpaid past their hold, in every agency.'),
            self::CompleteFinishedBookings => __('Completes checked-in bookings whose dates are over, in every agency.'),
            self::IssueSubscriptionInvoices => __('Issues the invoices subscriptions are due, and marks overdue ones past due.'),
            self::ChargeInvoicesAutomatically => __('Charges agencies\' saved cards, through Stripe, for the invoices auto-pay is due to pay.'),
            self::PruneAuditEvents => __('Removes audit events past the retention period, from the platform log and every agency\'s.'),
        };
    }

    /**
     * Determine if the job is due to run automatically, given when it last
     * finished: one that runs every minute always is; a daily one is once
     * per day, from midnight in the app's time zone.
     */
    public function isDue(?CarbonInterface $lastFinishedAt, CarbonInterface $now): bool
    {
        return match ($this) {
            self::ReleaseExpiredBookings => true,
            default => $lastFinishedAt === null || $lastFinishedAt->lt($now->copy()->startOfDay()),
        };
    }

    /**
     * Get how often the job runs automatically.
     */
    public function frequency(): string
    {
        return match ($this) {
            self::ReleaseExpiredBookings => __('Every minute'),
            default => __('Daily'),
        };
    }
}
