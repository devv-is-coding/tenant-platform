<?php

namespace App\Http\Resources\V1;

use App\Models\Payment;
use Illuminate\Http\Request;

/**
 * A payment against a customer's booking: cash or a transfer the desk
 * recorded, or a card payment Stripe settled.
 *
 * @mixin Payment
 */
class PaymentResource extends ApiResource
{
    /**
     * Transform the resource into an array.
     *
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'reference' => $this->reference,
            'amount' => MoneyResource::make($this->amount),
            'method' => self::enumValue($this->method),
            'status' => self::enumValue($this->status),
            'paid_at' => $this->paid_at?->toIso8601String(),
        ];
    }
}
