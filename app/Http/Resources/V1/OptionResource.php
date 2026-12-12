<?php

namespace App\Http\Resources\V1;

use App\Models\Option;
use Illuminate\Http\Request;

/**
 * One bookable option of a listing: a seat, a room type, a visa package.
 * Its `id` is what a booking line names.
 *
 * @mixin Option
 */
class OptionResource extends ApiResource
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
            'name' => $this->name,
            'description' => $this->description,
            'availability' => self::enumValue($this->availability_mode),
            'price' => MoneyResource::make($this->price),
            'min_nights' => $this->min_nights,
            'max_nights' => $this->max_nights,
        ];
    }
}
