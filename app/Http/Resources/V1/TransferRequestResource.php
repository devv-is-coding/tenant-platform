<?php

namespace App\Http\Resources\V1;

use App\Models\CustomerTransfer;
use Illuminate\Http\Request;

/**
 * A customer's request to move to this agency, as the app follows it.
 *
 * @mixin CustomerTransfer
 */
class TransferRequestResource extends ApiResource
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
            'status' => strtolower($this->status->name),
            'from_agency' => ['name' => $this->fromTenant?->name],
            'to_agency' => ['name' => $this->toTenant?->name],
            'requested_at' => $this->requested_at->toIso8601String(),
            'decided_at' => $this->decided_at?->toIso8601String(),
            'decline_reason' => $this->decline_reason,
        ];
    }
}
