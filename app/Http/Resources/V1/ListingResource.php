<?php

namespace App\Http\Resources\V1;

use App\Models\Item;
use App\Models\Tenant;
use App\ValueObjects\Money;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

/**
 * A published listing in the app's catalog list: enough for a card. Load
 * `featuredMedia` and `tourProfile`, and the cheapest active option as
 * `lowest_price_minor`, with the query.
 *
 * @mixin Item
 */
class ListingResource extends ApiResource
{
    /**
     * The longest summary a card gets.
     */
    private const SUMMARY_LENGTH = 200;

    /**
     * Transform the resource into an array.
     *
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $lowest = $this->getAttribute('lowest_price_minor');
        $description = $this->description === null ? '' : Str::squish(strip_tags($this->description));

        return [
            'slug' => $this->slug,
            'name' => $this->name,
            'type' => self::enumValue($this->item_type),
            'summary' => $description === '' ? null : Str::limit($description, self::SUMMARY_LENGTH),
            'from_price' => is_numeric($lowest) ? MoneyResource::make(Money::ofMinor((int) $lowest, $this->currency())) : null,
            'image_url' => $this->featuredMedia?->url(),
            'rating' => [
                'average' => $this->rating_avg === null ? null : round((float) $this->rating_avg, 1),
                'count' => $this->reviews_count,
            ],
            'departs_on' => $this->tourProfile?->departs_on->toDateString(),
            'returns_on' => $this->tourProfile?->returns_on->toDateString(),
        ];
    }

    protected function currency(): string
    {
        $tenant = tenant();

        return $tenant instanceof Tenant ? (string) $tenant->currency : 'PHP';
    }
}
