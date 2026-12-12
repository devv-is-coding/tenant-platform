<?php

namespace App\Http\Resources\V1;

use App\Models\Booking;
use App\Models\BookingLine;
use App\ValueObjects\Money;
use Illuminate\Http\Request;

/**
 * A customer's booking, as the app shows it: its statuses, money (what is
 * still owed included), its lines and its refunds. Load RELATIONS with it.
 *
 * @mixin Booking
 */
class BookingResource extends ApiResource
{
    /**
     * The relations to load before making one.
     */
    public const RELATIONS = ['lines', 'refunds'];

    /**
     * Transform the resource into an array.
     *
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'reference' => $this->reference,
            'status' => self::enumValue($this->approval_status),
            'payment_status' => self::enumValue($this->payment_status),
            'fulfilment_status' => self::enumValue($this->fulfilment_status),
            'rejection_reason' => $this->rejection_reason,
            'total' => MoneyResource::make($this->total),
            'amount_paid' => MoneyResource::make($this->amount_paid),
            'amount_refunded' => MoneyResource::make($this->amount_refunded),
            'balance' => MoneyResource::make($this->balance()),
            'expires_at' => $this->expires_at?->toIso8601String(),
            'approved_at' => $this->approved_at?->toIso8601String(),
            'cancelled_at' => $this->cancelled_at?->toIso8601String(),
            'created_at' => $this->created_at?->toIso8601String(),
            'lines' => $this->lines->map(fn (BookingLine $line): array => [
                'option_id' => $line->option_id,
                'listing_name' => $line->item_name,
                'option_name' => $line->option_name,
                'type' => self::enumValue($line->item_type),
                'quantity' => $line->quantity,
                'nights' => $line->nights,
                'starts_on' => $line->starts_on?->toDateString(),
                'ends_on' => $line->ends_on?->toDateString(),
                'adults' => $line->adults,
                'kids' => $line->kids,
                'unit_price' => MoneyResource::make(Money::ofMinor($line->unit_price_minor, $this->currency)),
                'line_total' => MoneyResource::make(Money::ofMinor($line->line_total_minor, $this->currency)),
            ])->values()->all(),
            'refunds' => RefundResource::collection($this->refunds),
        ];
    }
}
