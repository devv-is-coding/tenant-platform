<?php

namespace App\Enums;

/**
 * Backed by the `chat_requests.status` tinyint column.
 *
 * A customer asks (Waiting), one of the agency's staff takes it (Active), and
 * either side ends it (Closed). The customer can withdraw a request nobody
 * has taken yet (Cancelled).
 */
enum ChatRequestStatus: int
{
    case Waiting = 1;
    case Active = 2;
    case Closed = 3;
    case Cancelled = 4;

    /**
     * Get the human-readable label for the status.
     */
    public function label(): string
    {
        return match ($this) {
            self::Waiting => __('Waiting'),
            self::Active => __('Active'),
            self::Closed => __('Closed'),
            self::Cancelled => __('Cancelled'),
        };
    }

    /**
     * Get the Flux badge color the status is shown in.
     */
    public function color(): string
    {
        return match ($this) {
            self::Waiting => 'amber',
            self::Active => 'green',
            self::Closed, self::Cancelled => 'zinc',
        };
    }

    /**
     * Whether the chat is still open: waiting for staff, or under way.
     */
    public function isOpen(): bool
    {
        return $this === self::Waiting || $this === self::Active;
    }

    /**
     * The status as Firestore's chat header and its security rules spell it.
     */
    public function firestoreValue(): string
    {
        return strtolower($this->name);
    }
}
