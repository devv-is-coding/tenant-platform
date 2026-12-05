<?php

namespace App\Actions\Inventory;

use App\Enums\AuditAction;
use App\Enums\InventoryBatchReason;
use App\Models\InventoryBatch;
use App\Models\Option;
use App\Models\User;
use App\Services\Audit\AuditRecorder;
use App\Services\Inventory\AvailabilityService;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Adds a batch to an option's stock (TS-2): new units, or units taken away
 * by a correction or for maintenance, from a date, to a date, or for good.
 *
 * Staff type how many units; the reason gives the sign (a correction or a
 * withdrawal takes away), as the model insists. The batch records who added
 * it, always the signed-in member of staff (defect 8: the legacy recorded a
 * user who did not exist).
 *
 * A reduction never leaves a night with fewer units than bookings already
 * hold there (CP-1): that would oversell the option.
 */
class AddInventoryBatchAction
{
    public function __construct(
        private AuditRecorder $auditRecorder,
        private AvailabilityService $availability,
    ) {}

    /**
     * Add the batch.
     *
     * @param  array<string, mixed>  $input
     *
     * @throws ValidationException for an Unlimited option, or invalid input
     */
    public function handle(User $actor, Option $option, array $input): InventoryBatch
    {
        Gate::forUser($actor)->authorize('create', InventoryBatch::class);

        if (! $option->availability_mode->consumesInventory()) {
            throw ValidationException::withMessages(['quantity' => __('An unlimited option has no stock to add to.')]);
        }

        $validated = Validator::make($input, $this->rules(), [
            'effective_to.after_or_equal' => __('The batch must end on or after the day it starts.'),
        ])->validate();

        $reason = InventoryBatchReason::from((int) $validated['reason']);
        $units = (int) $validated['quantity'];
        $change = $reason->reducesCapacity() ? -$units : $units;
        $effectiveFrom = ($validated['effective_from'] ?? null) ?: null;
        $effectiveTo = ($validated['effective_to'] ?? null) ?: null;

        $batch = DB::transaction(function () use ($actor, $option, $validated, $reason, $units, $change, $effectiveFrom, $effectiveTo): InventoryBatch {
            Option::query()->whereKey($option->id)->lockForUpdate()->firstOrFail();

            $this->ensureNothingHeldIsLeftShort($option, $units, $change, $effectiveFrom, $effectiveTo);

            return InventoryBatch::create([
                'option_id' => $option->id,
                'quantity' => $change,
                'reason' => $reason,
                'notes' => ($validated['notes'] ?? null) ?: null,
                'effective_from' => $effectiveFrom,
                'effective_to' => $effectiveTo,
                'added_by' => $actor->id,
            ]);
        });

        $this->auditRecorder->recordTenantEvent(AuditAction::InventoryBatchAdded, $actor, subject: $batch, description: __(':change on :option: :reason.', [
            'change' => $batch->quantity > 0 ? "+{$batch->quantity}" : (string) $batch->quantity,
            'option' => $option->name,
            'reason' => mb_strtolower($reason->label()),
        ]));

        return $batch;
    }

    /**
     * Refuse a reduction that would leave fewer units on a night than
     * bookings already hold there, naming the nights and how many units can
     * be taken away at most (CP-1). Runs under the option's row lock, the
     * one a booking takes before it holds units, so none slips in between.
     *
     * @throws ValidationException
     */
    private function ensureNothingHeldIsLeftShort(Option $option, int $units, int $change, ?string $effectiveFrom, ?string $effectiveTo): void
    {
        $shortfalls = $this->availability->shortfallsAfter(
            $option,
            $change,
            $effectiveFrom === null ? null : CarbonImmutable::parse($effectiveFrom),
            $effectiveTo === null ? null : CarbonImmutable::parse($effectiveTo),
        );

        if ($shortfalls === []) {
            return;
        }

        $most = max(0, $units + min(array_map(fn (array $shortfall): int => $shortfall['left'] - $shortfall['held'], $shortfalls)));
        $heldNights = array_values(array_filter($shortfalls, fn (array $shortfall): bool => $shortfall['held'] > 0));

        if ($heldNights === []) {
            throw ValidationException::withMessages([
                'quantity' => trans_choice('{0} There are no units to take away over these dates.|{1} There is only 1 unit to take away over these dates.|[2,*] There are only :most units to take away over these dates.', $most, ['most' => $most]),
            ]);
        }

        $nights = collect($heldNights)
            ->take(3)
            ->map(fn (array $shortfall): string => __(':night (:held held, :left would be left)', [
                'night' => $shortfall['night']->format('j M Y'),
                'held' => $shortfall['held'],
                'left' => $shortfall['left'],
            ]))
            ->implode('; ');

        if (count($heldNights) > 3) {
            $nights .= __('; and :count more', ['count' => count($heldNights) - 3]);
        }

        throw ValidationException::withMessages([
            'quantity' => trans_choice('{0} Bookings already hold every unit on these dates, so none can be taken away: :nights.|{1} Bookings already hold units on these dates, so at most 1 unit can be taken away: :nights.|[2,*] Bookings already hold units on these dates, so at most :most units can be taken away: :nights.', $most, [
                'most' => $most,
                'nights' => $nights,
            ]),
        ]);
    }

    /**
     * Get the rules for a batch.
     *
     * @return array<string, array<int, mixed>>
     */
    public function rules(): array
    {
        return [
            'quantity' => ['required', 'integer', 'min:1', 'max:100000'],
            'reason' => ['required', Rule::enum(InventoryBatchReason::class)],
            'effective_from' => ['nullable', 'date_format:Y-m-d'],
            'effective_to' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:effective_from'],
            'notes' => ['nullable', 'string', 'max:500'],
        ];
    }
}
