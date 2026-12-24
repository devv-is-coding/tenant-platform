<?php

namespace App\Services\Catalog;

use App\Enums\ItemType;
use App\Models\Item;
use App\Models\Settings;
use Carbon\CarbonInterface;

/**
 * What a listing needs before it can be sent for approval or published
 * (UX-2): an option customers can book; for a tour or a hotel, a featured
 * image to lead it in the app; and for a tour, at least one stop on its route
 * and a departure still ahead (UX-8). The listing page shows these as a
 * checklist, and ListingApprovalAction refuses to send a listing missing any
 * of them, so the page is not the only guard.
 */
class ListingReadiness
{
    /**
     * Get each requirement and whether the listing meets it, in the order
     * the page lists them. The key names the part of the listing that meets
     * it (`options`, `gallery`, `itinerary` or `details`), so the page can
     * link there.
     *
     * @return list<array{key: string, label: string, met: bool}>
     */
    public function checksFor(Item $item): array
    {
        $checks = [
            ['key' => 'options', 'label' => __('At least one option on sale'), 'met' => $item->options()->where('is_active', true)->exists()],
        ];

        if ($item->item_type->needsFeaturedImage()) {
            $checks[] = ['key' => 'gallery', 'label' => __('A featured image'), 'met' => $item->featuredMedia()->exists()];
        }

        if ($item->item_type->allowsItinerary()) {
            $checks[] = ['key' => 'itinerary', 'label' => __('At least one stop on the route'), 'met' => $item->itineraryStops()->exists()];
        }

        if ($item->item_type === ItemType::Tour) {
            $checks[] = ['key' => 'details', 'label' => __('Departs today or later'), 'met' => $this->departedOn($item) === null];
        }

        return $checks;
    }

    /**
     * Get the requirements the listing does not meet yet.
     *
     * @return list<string>
     */
    public function missingFor(Item $item): array
    {
        return array_values(array_map(
            fn (array $check): string => $check['label'],
            array_filter($this->checksFor($item), fn (array $check): bool => ! $check['met']),
        ));
    }

    /**
     * Get the day a tour left, when that day is already past in the agency's
     * own timezone, so it can no longer be sold; null for a tour still to
     * depart, and for a hotel or visa, which have no departure.
     */
    public function departedOn(Item $item): ?CarbonInterface
    {
        $departsOn = $item->item_type === ItemType::Tour ? $item->tourProfile?->departs_on : null;

        if ($departsOn === null) {
            return null;
        }

        return $departsOn->toDateString() < Settings::current()->today() ? $departsOn : null;
    }
}
