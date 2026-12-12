<?php

namespace App\Http\Resources\V1;

use App\Enums\ItemType;
use App\Enums\PlanFeature;
use App\Models\BookingQuestion;
use App\Models\Item;
use App\Models\ItineraryStop;
use App\Models\Media;
use App\Models\Review;
use App\Models\Tenant;
use Illuminate\Http\Request;

/**
 * A published listing's page in the app: the card's fields, plus what its
 * type adds, its options and prices, photos, reviews, the questions a
 * booking answers (CP-10), and for a tour its itinerary.
 *
 * The itinerary's stops always show; its `route` (the stops that have
 * coordinates, for the map) needs the plan's itinerary map, and a stop with
 * no coordinates is left out of it rather than drawn at (0, 0).
 *
 * Load the relations ListingController::show() loads.
 *
 * @mixin Item
 */
class ListingDetailResource extends ListingResource
{
    /**
     * The most recent reviews the page shows.
     */
    public const REVIEWS_SHOWN = 10;

    /**
     * Transform the resource into an array.
     *
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            ...parent::toArray($request),
            'description' => $this->description,
            'profile' => $this->profile(),
            'options' => OptionResource::collection($this->options),
            'media' => $this->media->map(fn (Media $media): array => [
                'url' => $media->url(),
                'type' => self::enumValue($media->media_type),
                'description' => $media->description,
                'featured' => $media->featured_for_item_id !== null,
            ])->values()->all(),
            'reviews' => $this->reviews->map(fn (Review $review): array => [
                'customer_name' => $review->customer_name,
                'rating' => $review->rating,
                'title' => $review->title,
                'content' => $review->content,
                'created_at' => $review->created_at?->toIso8601String(),
            ])->values()->all(),
            'booking_questions' => $this->bookingQuestions->map(fn (BookingQuestion $question): array => [
                'id' => $question->id,
                'label' => $question->label,
                'type' => self::enumValue($question->question_type),
                'required' => $question->is_required,
                'choices' => $question->choices,
            ])->values()->all(),
            'itinerary' => $this->item_type->allowsItinerary() ? $this->itinerary() : null,
        ];
    }

    /**
     * What the listing's type adds.
     *
     * @return array<string, mixed>|null
     */
    private function profile(): ?array
    {
        return match ($this->item_type) {
            ItemType::Tour => $this->tourProfile === null ? null : [
                'max_adults' => $this->tourProfile->max_adults,
                'max_kids' => $this->tourProfile->max_kids,
                'baggage_allowance_kg' => $this->tourProfile->baggage_allowance_kg,
                'meeting_point' => $this->tourProfile->meeting_point,
                'inclusions' => $this->tourProfile->inclusions,
                'departs_on' => $this->tourProfile->departs_on->toDateString(),
                'returns_on' => $this->tourProfile->returns_on->toDateString(),
            ],
            ItemType::Hotel => $this->hotelProfile === null ? null : [
                'max_adults' => $this->hotelProfile->max_adults,
                'amenities' => $this->hotelProfile->amenities,
                'check_in_time' => $this->hotelProfile->check_in_time,
                'check_out_time' => $this->hotelProfile->check_out_time,
            ],
            ItemType::Visa => $this->visaProfile === null ? null : [
                'processing_days_min' => $this->visaProfile->processing_days_min,
                'processing_days_max' => $this->visaProfile->processing_days_max,
                'validity_days' => $this->visaProfile->validity_days,
                'requirements' => $this->visaProfile->requirements,
            ],
        };
    }

    /**
     * @return array{stops: array<int, array<string, mixed>>, route: array<int, array{sequence: int, latitude: float, longitude: float}>|null}
     */
    private function itinerary(): array
    {
        $tenant = tenant();
        $showsMap = $tenant instanceof Tenant && $tenant->hasFeature(PlanFeature::ItineraryMap);

        return [
            'stops' => $this->itineraryStops->map(fn (ItineraryStop $stop): array => [
                'sequence' => $stop->sequence,
                'location' => $stop->location,
                'country_code' => $stop->country_code,
                'starts_on' => $stop->starts_on?->toDateString(),
                'ends_on' => $stop->ends_on?->toDateString(),
            ])->values()->all(),
            'route' => ! $showsMap ? null : $this->itineraryStops
                ->filter(fn (ItineraryStop $stop): bool => $stop->latitude !== null && $stop->longitude !== null)
                ->map(fn (ItineraryStop $stop): array => [
                    'sequence' => $stop->sequence,
                    'latitude' => (float) $stop->latitude,
                    'longitude' => (float) $stop->longitude,
                ])->values()->all(),
        ];
    }
}
