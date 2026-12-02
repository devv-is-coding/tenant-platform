<?php

namespace App\Actions\Inventory;

use App\Enums\AuditAction;
use App\Enums\InventoryBatchReason;
use App\Models\InventoryBatch;
use App\Models\Option;
use App\Models\User;
use App\Services\Audit\AuditRecorder;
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
 */
class AddInventoryBatchAction
{
    public function __construct(private AuditRecorder $auditRecorder) {}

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

        $batch = InventoryBatch::create([
            'option_id' => $option->id,
            'quantity' => $reason->reducesCapacity() ? -$units : $units,
            'reason' => $reason,
            'notes' => ($validated['notes'] ?? null) ?: null,
            'effective_from' => ($validated['effective_from'] ?? null) ?: null,
            'effective_to' => ($validated['effective_to'] ?? null) ?: null,
            'added_by' => $actor->id,
        ]);

        $this->auditRecorder->recordTenantEvent(AuditAction::InventoryBatchAdded, $actor, subject: $batch, description: __(':change on :option: :reason.', [
            'change' => $batch->quantity > 0 ? "+{$batch->quantity}" : (string) $batch->quantity,
            'option' => $option->name,
            'reason' => mb_strtolower($reason->label()),
        ]));

        return $batch;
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
