<?php

namespace App\Enums;

/**
 * The platform's scheduled jobs (routes/console.php), each backed by its
 * Artisan command. The super admin's dashboard runs them by hand, for when the
 * scheduler is off, and only these: a value that is not a case is never run.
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
     * Get how often the scheduler runs the job.
     */
    public function frequency(): string
    {
        return match ($this) {
            self::ReleaseExpiredBookings => __('Every minute'),
            default => __('Daily'),
        };
    }
}
