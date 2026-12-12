<?php

namespace App\Http\Resources\V1;

use App\Models\Refund;
use Illuminate\Http\Request;

/**
 * Money a customer asked back on a booking, and where the agency's decision
 * stands: asked, approved (perhaps for less), rejected with a reason, or
 * paid out.
 *
 * @mixin Refund
 */
class RefundResource extends ApiResource
{
    /**
     * Transform the resource into an array.
     *
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'status' => self::enumValue($this->status),
            'type' => self::enumValue($this->type),
            'amount' => MoneyResource::make($this->amount),
            'reason' => $this->reason,
            'decision_reason' => $this->decision_reason,
            'requested_at' => $this->requested_at?->toIso8601String(),
            'decided_at' => $this->decided_at?->toIso8601String(),
            'processed_at' => $this->processed_at?->toIso8601String(),
        ];
    }
}
