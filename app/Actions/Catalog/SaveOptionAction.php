<?php

namespace App\Actions\Catalog;

use App\Enums\AuditAction;
use App\Enums\AvailabilityMode;
use App\Enums\ItemType;
use App\Models\Item;
use App\Models\Option;
use App\Models\User;
use App\Services\Audit\AuditRecorder;
use App\ValueObjects\Money;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * A listing's options, the units customers book (TS-1): a seat on a tour, a
 * visa application, a room type sold by the night or as a package.
 *
 * Options follow their listing: changed only while it is a draft or was
 * rejected. How an option is sold is fixed once it exists, since its stock
 * and any bookings depend on it; an option is turned off rather than
 * deleted, as bookings may point at it. Prices are typed in the agency's
 * currency and stored as Money.
 */
class SaveOptionAction
{
    public function __construct(private AuditRecorder $auditRecorder) {}

    /**
     * Add an option to the listing.
     *
     * @param  array<string, mixed>  $input
     *
     * @throws ValidationException
     */
    public function create(User $actor, Item $item, array $input): Option
    {
        Gate::forUser($actor)->authorize('update', $item);

        $validated = $this->validate($item, $input);
        $mode = AvailabilityMode::from((int) $validated['availability_mode']);

        $option = Option::create([
            'item_id' => $item->id,
            'name' => $validated['name'],
            'description' => $validated['description'] ?? null,
            'availability_mode' => $mode,
            'price' => $this->price($validated['price']),
            ...$this->nights($mode, $validated),
            'created_by' => $actor->id,
        ]);

        $this->auditRecorder->recordTenantEvent(AuditAction::OptionCreated, $actor, subject: $option, description: __(':option added to :item at :price.', ['option' => $option->name, 'item' => $item->name, 'price' => $option->price->format()]));

        return $option;
    }

    /**
     * Change an option's name, description, price and length of stay. How it
     * is sold stays as it was.
     *
     * @param  array<string, mixed>  $input
     *
     * @throws ValidationException
     */
    public function update(User $actor, Option $option, array $input): Option
    {
        $item = Item::query()->findOrFail($option->item_id);
        Gate::forUser($actor)->authorize('update', $item);

        $validated = $this->validate($item, [...$input, 'availability_mode' => $option->availability_mode->value]);

        $option->update([
            'name' => $validated['name'],
            'description' => $validated['description'] ?? null,
            'price' => $this->price($validated['price']),
            ...$this->nights($option->availability_mode, $validated),
        ]);

        $this->auditRecorder->recordTenantEvent(AuditAction::OptionUpdated, $actor, subject: $option, description: __(':option on :item changed; :price.', ['option' => $option->name, 'item' => $item->name, 'price' => $option->price->format()]));

        return $option;
    }

    /**
     * Turn an option off, so it is not sold, or back on.
     */
    public function setActive(User $actor, Option $option, bool $active): Option
    {
        $item = Item::query()->findOrFail($option->item_id);
        Gate::forUser($actor)->authorize('update', $item);

        $option->update(['is_active' => $active]);

        $this->auditRecorder->recordTenantEvent(AuditAction::OptionUpdated, $actor, subject: $option, description: $active
            ? __(':option on :item turned on.', ['option' => $option->name, 'item' => $item->name])
            : __(':option on :item turned off.', ['option' => $option->name, 'item' => $item->name]));

        return $option;
    }

    /**
     * Get the rules for an option of the listing: only a hotel sells by the
     * night, and only a per-night option has a length of stay.
     *
     * @return array<string, array<int, mixed>>
     */
    public function rules(Item $item): array
    {
        $modes = array_filter(
            AvailabilityMode::cases(),
            fn (AvailabilityMode $mode): bool => $mode !== AvailabilityMode::Nightly || $item->item_type === ItemType::Hotel,
        );

        return [
            'name' => ['required', 'string', 'max:255'],
            'description' => ['nullable', 'string', 'max:2000'],
            'availability_mode' => ['required', Rule::in(array_map(fn (AvailabilityMode $mode): int => $mode->value, $modes))],
            'price' => ['required', 'string', 'regex:/^\d{1,9}(\.\d{1,2})?$/'],
            'min_nights' => ['nullable', 'required_if:availability_mode,'.AvailabilityMode::Nightly->value, 'integer', 'min:1', 'max:365'],
            'max_nights' => ['nullable', 'integer', 'max:365', 'gte:min_nights'],
        ];
    }

    /**
     * Validate the input for an option of the listing.
     *
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     *
     * @throws ValidationException
     */
    private function validate(Item $item, array $input): array
    {
        return Validator::make($input, $this->rules($item), [
            'availability_mode.in' => __('Only a hotel sells by the night.'),
            'price.regex' => __('Enter the price as a number with at most two decimal places, without commas.'),
            'min_nights.required_if' => __('Say the shortest stay, in nights.'),
            'max_nights.gte' => __('The longest stay cannot be shorter than the shortest.'),
        ])->validate();
    }

    /**
     * Read the price typed in the agency's currency.
     */
    private function price(string $amount): Money
    {
        return Money::parse($amount, (string) tenant('currency'));
    }

    /**
     * Get the length-of-stay columns: only a per-night option has them.
     *
     * @param  array<string, mixed>  $validated
     * @return array{min_nights: int|null, max_nights: int|null}
     */
    private function nights(AvailabilityMode $mode, array $validated): array
    {
        if ($mode !== AvailabilityMode::Nightly) {
            return ['min_nights' => null, 'max_nights' => null];
        }

        $max = $validated['max_nights'] ?? null;

        return [
            'min_nights' => (int) $validated['min_nights'],
            'max_nights' => $max === null || $max === '' ? null : (int) $max,
        ];
    }
}
