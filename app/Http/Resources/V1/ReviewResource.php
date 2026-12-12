<?php

namespace App\Http\Resources\V1;

use App\Models\Review;
use Illuminate\Http\Request;

/**
 * The review a customer wrote on their booking. Load `item` with it.
 *
 * @mixin Review
 */
class ReviewResource extends ApiResource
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
            'listing' => ['slug' => $this->item->slug, 'name' => $this->item->name],
            'rating' => $this->rating,
            'title' => $this->title,
            'content' => $this->content,
            'created_at' => $this->created_at?->toIso8601String(),
        ];
    }
}
