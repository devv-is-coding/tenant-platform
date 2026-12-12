<?php

namespace App\Actions\Catalog;

use App\Enums\AuditAction;
use App\Enums\ItemStatus;
use App\Enums\ItemType;
use App\Models\HotelProfile;
use App\Models\Item;
use App\Models\TourProfile;
use App\Models\User;
use App\Models\VisaProfile;
use App\Services\Audit\AuditRecorder;
use Closure;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Writes a listing and its type's profile together (TS-1): a tour's group
 * size, meeting point, inclusions and dates; a visa's processing and
 * validity; a hotel's guests, amenities and check-in times.
 *
 * A new listing starts as a draft. A listing is changed only while it is a
 * draft or was rejected, checked again under its row lock, so a listing a
 * manager is reviewing cannot change under them. Lists (inclusions,
 * requirements, amenities) come in as one entry per line.
 */
class SaveListingAction
{
    public function __construct(private AuditRecorder $auditRecorder) {}

    /**
     * Write a new draft listing of the given type.
     *
     * @param  array<string, mixed>  $input
     *
     * @throws ValidationException
     */
    public function create(User $actor, ItemType $type, array $input): Item
    {
        Gate::forUser($actor)->authorize('create', Item::class);

        $validated = $this->validate($type, $input);

        return DB::transaction(function () use ($actor, $type, $validated): Item {
            $item = Item::create([
                'item_type' => $type,
                'item_status' => ItemStatus::Draft,
                'name' => $validated['name'],
                'slug' => $this->uniqueSlug($validated['name']),
                'description' => $validated['description'] ?? null,
                'created_by' => $actor->id,
                'edited_by' => $actor->id,
            ]);

            $this->profileOf($item)->create($this->profileAttributes($type, $validated));

            $this->auditRecorder->recordTenantEvent(AuditAction::ItemCreated, $actor, subject: $item, description: __(':item written as a draft.', ['item' => $item->name]));

            return $item;
        });
    }

    /**
     * Change a draft or rejected listing and its profile. The slug stays, so
     * links to the listing keep working.
     *
     * @param  array<string, mixed>  $input
     *
     * @throws ValidationException
     */
    public function update(User $actor, Item $item, array $input): Item
    {
        Gate::forUser($actor)->authorize('update', $item);

        $validated = $this->validate($item->item_type, $input, $item);

        return DB::transaction(function () use ($actor, $item, $validated): Item {
            $locked = Item::query()->whereKey($item->id)->lockForUpdate()->firstOrFail();

            if (! $locked->item_status->isEditable()) {
                throw ValidationException::withMessages(['listing' => __('Only a draft or a listing sent back to its writer can be changed. This one is :status.', ['status' => mb_strtolower($locked->item_status->label())])]);
            }

            $locked->forceFill([
                'name' => $validated['name'],
                'description' => $validated['description'] ?? null,
                'edited_by' => $actor->id,
            ])->save();

            $this->profileOf($locked)->updateOrCreate(['item_id' => $locked->id], $this->profileAttributes($locked->item_type, $validated));

            $this->auditRecorder->recordTenantEvent(AuditAction::ItemUpdated, $actor, subject: $locked, description: __(':item changed.', ['item' => $locked->name]));

            return $locked;
        });
    }

    /**
     * Get the rules for a listing of the type: the common fields, then the
     * type's profile. The name is unique among the agency's live listings,
     * whatever its case (CP-5, the capstone's `item_name_exists`); the
     * listing being changed keeps its own, and a deleted one's is free.
     *
     * @return array<string, array<int, mixed>>
     */
    public function rules(ItemType $type, ?Item $item = null): array
    {
        return [
            'name' => ['required', 'string', 'max:255', $this->uniqueNameRule($item)],
            'description' => ['nullable', 'string', 'max:5000'],
            ...match ($type) {
                ItemType::Tour => [
                    'max_adults' => ['required', 'integer', 'min:1', 'max:500'],
                    'max_kids' => ['required', 'integer', 'min:0', 'max:500'],
                    'baggage_allowance_kg' => ['nullable', 'integer', 'min:0', 'max:100'],
                    'meeting_point' => ['required', 'string', 'max:255'],
                    'inclusions' => ['nullable', 'string', 'max:5000'],
                    'departs_on' => ['required', 'date_format:Y-m-d'],
                    'returns_on' => ['required', 'date_format:Y-m-d', 'after_or_equal:departs_on'],
                ],
                ItemType::Visa => [
                    'processing_days_min' => ['required', 'integer', 'min:1', 'max:365'],
                    'processing_days_max' => ['required', 'integer', 'max:365', 'gte:processing_days_min'],
                    'validity_days' => ['required', 'integer', 'min:1', 'max:3650'],
                    'requirements' => ['nullable', 'string', 'max:5000'],
                ],
                ItemType::Hotel => [
                    'max_adults' => ['required', 'integer', 'min:1', 'max:50'],
                    'amenities' => ['nullable', 'string', 'max:5000'],
                    'check_in_time' => ['required', 'date_format:H:i'],
                    'check_out_time' => ['required', 'date_format:H:i'],
                ],
            },
        ];
    }

    /**
     * Validate the input for a listing of the type.
     *
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     *
     * @throws ValidationException
     */
    private function validate(ItemType $type, array $input, ?Item $item = null): array
    {
        return Validator::make($input, $this->rules($type, $item), [
            'returns_on.after_or_equal' => __('The tour must return on or after the day it departs.'),
            'processing_days_max.gte' => __('The longest processing time cannot be shorter than the shortest.'),
        ])->validate();
    }

    /**
     * Refuse a name another live listing of the agency already has, in any
     * case.
     *
     * @return Closure(string, mixed, Closure(string): mixed): void
     */
    private function uniqueNameRule(?Item $item): Closure
    {
        return function (string $attribute, mixed $value, Closure $fail) use ($item): void {
            $taken = Item::query()
                ->whereRaw('lower(name) = ?', [mb_strtolower(trim((string) $value))])
                ->when($item, fn (Builder $query, Item $item): Builder => $query->whereKeyNot($item->id))
                ->exists();

            if ($taken) {
                $fail(__('Another listing is already called that. Give this one a name of its own.'));
            }
        };
    }

    /**
     * Get the profile's columns from the validated input.
     *
     * @param  array<string, mixed>  $validated
     * @return array<string, mixed>
     */
    private function profileAttributes(ItemType $type, array $validated): array
    {
        return match ($type) {
            ItemType::Tour => [
                'max_adults' => (int) $validated['max_adults'],
                'max_kids' => (int) $validated['max_kids'],
                'baggage_allowance_kg' => $validated['baggage_allowance_kg'] === null || $validated['baggage_allowance_kg'] === '' ? null : (int) $validated['baggage_allowance_kg'],
                'meeting_point' => $validated['meeting_point'],
                'inclusions' => $this->lines($validated['inclusions'] ?? null),
                'departs_on' => $validated['departs_on'],
                'returns_on' => $validated['returns_on'],
            ],
            ItemType::Visa => [
                'processing_days_min' => (int) $validated['processing_days_min'],
                'processing_days_max' => (int) $validated['processing_days_max'],
                'validity_days' => (int) $validated['validity_days'],
                'requirements' => $this->lines($validated['requirements'] ?? null),
            ],
            ItemType::Hotel => [
                'max_adults' => (int) $validated['max_adults'],
                'amenities' => $this->lines($validated['amenities'] ?? null),
                'check_in_time' => $validated['check_in_time'],
                'check_out_time' => $validated['check_out_time'],
            ],
        };
    }

    /**
     * Get the relation that holds the listing's profile.
     *
     * @return HasOne<TourProfile, Item>|HasOne<VisaProfile, Item>|HasOne<HotelProfile, Item>
     */
    private function profileOf(Item $item): HasOne
    {
        return match ($item->item_type) {
            ItemType::Tour => $item->tourProfile(),
            ItemType::Visa => $item->visaProfile(),
            ItemType::Hotel => $item->hotelProfile(),
        };
    }

    /**
     * Split text into its non-empty lines.
     *
     * @return list<string>
     */
    private function lines(?string $text): array
    {
        return array_values(array_filter(
            array_map('trim', preg_split('/\R/', (string) $text) ?: []),
            fn (string $line): bool => $line !== '',
        ));
    }

    /**
     * Make a slug from the name that no listing of the agency has, deleted
     * ones included, since their slug still holds the unique key.
     */
    private function uniqueSlug(string $name): string
    {
        $base = Str::limit(Str::slug($name), 200, '') ?: 'listing';
        $slug = $base;

        for ($suffix = 2; Item::withTrashed()->where('slug', $slug)->exists(); $suffix++) {
            $slug = "{$base}-{$suffix}";
        }

        return $slug;
    }
}
