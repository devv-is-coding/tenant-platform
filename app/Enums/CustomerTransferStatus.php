<?php

namespace App\Enums;

/**
 * Backed by the `customer_transfers.status` tinyint column.
 *
 * A customer asks to move to another agency; the agency they belong to
 * releases them or declines, and the customer can cancel while it waits.
 * Only Pending is open to a decision.
 */
enum CustomerTransferStatus: int
{
    case Pending = 1;
    case Released = 2;
    case Declined = 3;
    case Cancelled = 4;

    /**
     * Get the human-readable label for the status.
     */
    public function label(): string
    {
        return match ($this) {
            self::Pending => __('Pending'),
            self::Released => __('Released'),
            self::Declined => __('Declined'),
            self::Cancelled => __('Cancelled'),
        };
    }

    /**
     * Get the Flux badge color the status is shown in.
     */
    public function color(): string
    {
        return match ($this) {
            self::Pending => 'amber',
            self::Released => 'green',
            self::Declined, self::Cancelled => 'zinc',
        };
    }
}
