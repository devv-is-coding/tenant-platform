<?php

namespace App\Actions\Catalog;

use App\Enums\AuditAction;
use App\Models\Item;
use App\Models\ItineraryStop;
use App\Models\User;
use App\Services\Audit\AuditRecorder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;
use Illuminate\Validation\Validator as ValidatorInstance;

/**
 * A tour's stops, in route order: where it goes and when (TS-1), and where
 * each stop is on the map (TS-3, defect 11: the legacy had coordinate
 * columns and never filled one).
 *
 * The stops follow their listing: added, changed, reordered and removed
 * only while it is a draft or was rejected, and each stay inside the tour's
 * own dates.
 * Placing a stop on the map works whatever the listing's status, and needs
 * ItineraryMap. Each change is recorded against the tour.
 */
class SaveItineraryStopAction
{
    public function __construct(private AuditRecorder $auditRecorder) {}

    /**
     * Add a stop at the end of the tour's route.
     *
     * @param  array<string, mixed>  $input
     *
     * @throws ValidationException
     */
    public function add(User $actor, Item $tour, array $input): ItineraryStop
    {
        Gate::forUser($actor)->authorize('update', $tour);

        $validated = $this->validate($tour, $input);

        return DB::transaction(function () use ($actor, $tour, $validated): ItineraryStop {
            $stop = ItineraryStop::create([
                'item_id' => $tour->id,
                'sequence' => ItineraryStop::nextSequenceFor($tour),
                ...$this->attributes($validated),
            ]);

            $this->auditRecorder->recordTenantEvent(AuditAction::ItemUpdated, $actor, subject: $tour, description: __('Stop :location added to :item.', ['location' => $stop->location, 'item' => $tour->name]));

            return $stop;
        });
    }

    /**
     * Change a stop's place and dates.
     *
     * @param  array<string, mixed>  $input
     *
     * @throws ValidationException
     */
    public function update(User $actor, ItineraryStop $stop, array $input): ItineraryStop
    {
        $tour = $this->tourOf($stop);
        Gate::forUser($actor)->authorize('update', $tour);

        $validated = $this->validate($tour, $input);

        $stop->update($this->attributes($validated));

        $this->auditRecorder->recordTenantEvent(AuditAction::ItemUpdated, $actor, subject: $tour, description: __('Stop :location on :item changed.', ['location' => $stop->location, 'item' => $tour->name]));

        return $stop;
    }

    /**
     * Take a stop off the route. Its sequence stays taken.
     */
    public function remove(User $actor, ItineraryStop $stop): void
    {
        $tour = $this->tourOf($stop);
        Gate::forUser($actor)->authorize('update', $tour);

        $stop->delete();

        $this->auditRecorder->recordTenantEvent(AuditAction::ItemUpdated, $actor, subject: $tour, description: __('Stop :location removed from :item.', ['location' => $stop->location, 'item' => $tour->name]));
    }

    /**
     * Move a stop one place earlier (-1) or later (1) on the route, swapping
     * it with its neighbour (UX-7). The first stop goes no earlier and the
     * last no later.
     *
     * Each stop's sequence is unique on the tour, so the two pass through a
     * sequence no stop has had, then take each other's.
     */
    public function move(User $actor, ItineraryStop $stop, int $by): void
    {
        $tour = $this->tourOf($stop);
        Gate::forUser($actor)->authorize('update', $tour);

        DB::transaction(function () use ($actor, $tour, $stop, $by): void {
            $route = ItineraryStop::query()->where('item_id', $tour->id)->orderBy('sequence')->lockForUpdate()->get()->values();
            $index = $route->search(fn (ItineraryStop $candidate): bool => $candidate->id === $stop->id);
            $moving = $index === false ? null : $route->get($index);
            $neighbour = $index === false ? null : $route->get($index + ($by < 0 ? -1 : 1));

            if ($moving === null || $neighbour === null) {
                return;
            }

            [$from, $to] = [$moving->sequence, $neighbour->sequence];
            $moving->forceFill(['sequence' => ItineraryStop::nextSequenceFor($tour)])->save();
            $neighbour->forceFill(['sequence' => $from])->save();
            $moving->forceFill(['sequence' => $to])->save();

            $this->auditRecorder->recordTenantEvent(AuditAction::ItemUpdated, $actor, subject: $tour, description: $by < 0
                ? __('Stop :location on :item moved earlier.', ['location' => $moving->location, 'item' => $tour->name])
                : __('Stop :location on :item moved later.', ['location' => $moving->location, 'item' => $tour->name]));
        });
    }

    /**
     * Put a stop on the map, or take it off with no coordinates.
     *
     * @param  array<string, mixed>  $input  `latitude` and `longitude`, both or neither
     *
     * @throws ValidationException for a coordinate off the globe, or only one of the two
     */
    public function placeOnMap(User $actor, ItineraryStop $stop, array $input): ItineraryStop
    {
        $tour = $this->tourOf($stop);
        Gate::forUser($actor)->authorize('mapStops', $tour);

        $validated = Validator::make($input, [
            'latitude' => ['nullable', 'required_with:longitude', 'numeric', 'between:-90,90'],
            'longitude' => ['nullable', 'required_with:latitude', 'numeric', 'between:-180,180'],
        ], [
            'latitude.between' => __('The latitude must be between -90 and 90.'),
            'longitude.between' => __('The longitude must be between -180 and 180.'),
        ])->validate();

        $latitude = $validated['latitude'] ?? null;
        $longitude = $validated['longitude'] ?? null;

        $stop->forceFill([
            'latitude' => $latitude === null || $latitude === '' ? null : round((float) $latitude, 6),
            'longitude' => $longitude === null || $longitude === '' ? null : round((float) $longitude, 6),
        ])->save();

        $this->auditRecorder->recordTenantEvent(AuditAction::ItemUpdated, $actor, subject: $tour, description: $stop->latitude === null
            ? __('Stop :location on :item taken off the map.', ['location' => $stop->location, 'item' => $tour->name])
            : __('Stop :location on :item placed on the map.', ['location' => $stop->location, 'item' => $tour->name]));

        return $stop;
    }

    /**
     * Get the rules for a stop's place and dates.
     *
     * @return array<string, array<int, mixed>>
     */
    public function rules(): array
    {
        return [
            'location' => ['required', 'string', 'max:255'],
            'country_code' => ['nullable', 'string', 'size:2', 'alpha'],
            'starts_on' => ['nullable', 'date_format:Y-m-d'],
            'ends_on' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:starts_on'],
        ];
    }

    /**
     * Validate a stop's place and dates, its dates inside the tour's own.
     *
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     *
     * @throws ValidationException
     */
    private function validate(Item $tour, array $input): array
    {
        $profile = $tour->tourProfile;

        return Validator::make($input, $this->rules(), [
            'ends_on.after_or_equal' => __('The stop must end on or after the day it starts.'),
            'country_code.size' => __('Use the two-letter country code, such as JP.'),
            'country_code.alpha' => __('Use the two-letter country code, such as JP.'),
        ])->after(function (ValidatorInstance $validator) use ($profile): void {
            if ($profile === null) {
                return;
            }

            foreach (['starts_on', 'ends_on'] as $field) {
                $date = $validator->getData()[$field] ?? null;

                if (is_string($date) && $date !== '' && ! $validator->errors()->has($field)
                    && ($date < $profile->departs_on->toDateString() || $date > $profile->returns_on->toDateString())) {
                    $validator->errors()->add($field, __('Keep the stop within the tour, :from to :to.', [
                        'from' => $profile->departs_on->toFormattedDateString(),
                        'to' => $profile->returns_on->toFormattedDateString(),
                    ]));
                }
            }
        })->validate();
    }

    /**
     * Get the stop's columns from the validated input.
     *
     * @param  array<string, mixed>  $validated
     * @return array<string, mixed>
     */
    private function attributes(array $validated): array
    {
        $countryCode = $validated['country_code'] ?? null;

        return [
            'location' => $validated['location'],
            'country_code' => $countryCode === null || $countryCode === '' ? null : mb_strtoupper($countryCode),
            'starts_on' => ($validated['starts_on'] ?? null) ?: null,
            'ends_on' => ($validated['ends_on'] ?? null) ?: null,
        ];
    }

    /**
     * Get the tour the stop belongs to.
     */
    private function tourOf(ItineraryStop $stop): Item
    {
        return Item::query()->with('tourProfile')->findOrFail($stop->item_id);
    }
}
