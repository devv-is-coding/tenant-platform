<?php

namespace App\Http\Resources\V1;

use App\Models\CheckIn;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * A check-in at a tour stop, as the app shows it: where, on which booking,
 * and the stop time it was recorded at.
 *
 * @mixin CheckIn
 */
class CheckInResource extends JsonResource
{
    /**
     * Transform the resource into an array.
     *
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'stop' => $this->stop_label,
            'booking' => $this->booking?->reference,
            'checked_in_at' => $this->checked_in_at->toIso8601String(),
        ];
    }
}
