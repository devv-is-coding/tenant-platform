<?php

namespace App\Actions\Catalog;

use App\Concerns\RequiresDeletionReason;
use App\Enums\AuditAction;
use App\Models\Item;
use App\Models\User;
use App\Services\Audit\AuditRecorder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

/**
 * Deletes a listing (CP-5, the capstone's `delete_item`): any member of
 * staff, whatever its status. The delete is soft, records who did it, and
 * is audited with the reason they gave, as every delete is (PRODUCT.md);
 * the listing leaves the catalog and can no longer be booked.
 *
 * Bookings already made on it stand: each line keeps the listing's name,
 * option and price as they were sold, so the desk still serves them. Its
 * name is free for a new listing again (names are unique among live ones).
 */
class DeleteListingAction
{
    use RequiresDeletionReason;

    public function __construct(private AuditRecorder $auditRecorder) {}

    /**
     * Soft-delete the listing.
     *
     * @param  array<string, mixed>  $input  with `delete_reason`
     *
     * @throws ValidationException for no reason
     */
    public function handle(User $actor, Item $item, array $input): void
    {
        Gate::forUser($actor)->authorize('delete', $item);
        $reason = $this->validatedReason($input);

        DB::transaction(function () use ($actor, $item, $reason): void {
            $locked = Item::query()->whereKey($item->id)->lockForUpdate()->firstOrFail();

            $locked->forceFill(['deleted_by' => $actor->id])->save();
            $locked->delete();

            $this->auditRecorder->recordTenantEvent(AuditAction::ItemDeleted, $actor, subject: $locked, description: $reason);
        });
    }
}
