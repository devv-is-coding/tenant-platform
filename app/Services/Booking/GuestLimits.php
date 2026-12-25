<?php

namespace App\Services\Booking;

use App\Enums\ItemType;
use App\Models\Option;

/**
 * How many guests a booking line may bring: the listing's own limit for each
 * unit booked, so two rooms for two adults each take four. The one rule for
 * every place that books: the desk's new-booking wizard checks its step with
 * it, and BookingService checks again as it writes the booking.
 *
 * Null is no limit: a hotel sets none for children, a visa none at all.
 */
final readonly class GuestLimits
{
    private function __construct(
        private string $optionName,
        private int $quantity,
        public ?int $adults,
        public ?int $kids,
    ) {}

    /**
     * Get the limits for that many of the option. Load `item.tourProfile` and
     * `item.hotelProfile` with it.
     */
    public static function of(Option $option, int $quantity): self
    {
        $item = $option->item;

        [$adults, $kids] = match ($item?->item_type) {
            ItemType::Tour => [$item->tourProfile?->max_adults, $item->tourProfile?->max_kids],
            ItemType::Hotel => [$item->hotelProfile?->max_adults, null],
            default => [null, null],
        };

        return new self(
            $option->name,
            $quantity,
            $adults === null ? null : $adults * $quantity,
            $kids === null ? null : $kids * $quantity,
        );
    }

    /**
     * Get what is wrong with the guests, worded for whoever books: a message
     * for each of `adults` and `kids` that is over its limit, none when they fit.
     *
     * @return array{adults?: string, kids?: string}
     */
    public function problems(int $adults, int $kids): array
    {
        $problems = [];

        if ($this->adults !== null && $adults > $this->adults) {
            $problems['adults'] = __(':option takes at most :limit adults for the :quantity booked.', [
                'option' => $this->optionName, 'limit' => $this->adults, 'quantity' => $this->quantity,
            ]);
        }

        if ($this->kids !== null && $kids > $this->kids) {
            $problems['kids'] = $this->kids === 0
                ? __(':option does not take children.', ['option' => $this->optionName])
                : __(':option takes at most :limit children for the :quantity booked.', [
                    'option' => $this->optionName, 'limit' => $this->kids, 'quantity' => $this->quantity,
                ]);
        }

        return $problems;
    }
}
