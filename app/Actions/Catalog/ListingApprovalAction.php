<?php

namespace App\Actions\Catalog;

use App\Enums\AuditAction;
use App\Enums\ItemStatus;
use App\Events\ListingDecided;
use App\Models\Item;
use App\Models\Settings;
use App\Models\User;
use App\Services\Audit\AuditRecorder;
use App\Services\Catalog\ListingReadiness;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

/**
 * The listing approval workflow (TM-1): staff send a listing for approval
 * (and may take it back before a decision, UX-7), a manager approves or
 * rejects it with a reason, and publishing it is a step
 * of its own, so an approved listing stays internal until someone puts it on
 * sale. Only a published listing is ever shown to customers.
 *
 * Every step follows ItemStatus::allowedTransitions(), locks the listing's
 * row first so two managers deciding at once cannot both move it, and
 * writes its own audit event. An agency that turned off
 * `requires_listing_approval` publishes a listing the moment it is sent.
 */
class ListingApprovalAction
{
    public function __construct(private AuditRecorder $auditRecorder, private ListingReadiness $readiness) {}

    /**
     * Send a draft or rejected listing for a manager's approval, or publish
     * it at once when the agency does not ask for one.
     *
     * A manager or the Admin sending their own listing approves it as they
     * send it (CP-3, the capstone's "manager items auto-approve"): it passes
     * through Pending to Approved in one step, and is still published as a
     * step of its own. Staff listings wait for a decider.
     *
     * Only a listing with what it needs is sent (ListingReadiness, UX-2); the
     * status is checked first, so a listing that cannot be sent at all says
     * so rather than listing what it lacks.
     *
     * @throws ValidationException for a listing that cannot be sent from its status, or is missing what it needs
     */
    public function submit(User $actor, Item $item): Item
    {
        Gate::forUser($actor)->authorize('submit', $item);

        return DB::transaction(function () use ($actor, $item): Item {
            $locked = $this->lockFor($item, ItemStatus::Pending, [ItemStatus::Draft, ItemStatus::Rejected], __('sent for approval'));
            $before = $locked->item_status;
            $missing = $this->readiness->missingFor($locked);

            if ($missing !== []) {
                throw ValidationException::withMessages([
                    'readiness' => __('Finish the listing before sending it: :missing.', ['missing' => mb_strtolower(implode(', ', $missing))]),
                ]);
            }

            if (! Settings::current()->requires_listing_approval) {
                $locked->forceFill([
                    'item_status' => ItemStatus::Published,
                    'submitted_at' => now(),
                    'approved_at' => now(),
                    'approved_by' => $actor->id,
                    'published_at' => now(),
                ])->save();

                $this->record($actor, AuditAction::ItemPublished, $locked, $before, __(':item published without approval; the agency does not ask for one.', ['item' => $locked->name]));

                return $locked;
            }

            if (Gate::forUser($actor)->allows('decide', $locked)) {
                $locked->forceFill([
                    'item_status' => ItemStatus::Approved,
                    'submitted_at' => now(),
                    'approved_at' => now(),
                    'approved_by' => $actor->id,
                ])->save();

                $this->record($actor, AuditAction::ItemApproved, $locked, $before, __(':item approved as it was sent; a manager\'s own listing needs no second approval.', ['item' => $locked->name]));

                return $locked;
            }

            $locked->forceFill(['item_status' => ItemStatus::Pending, 'submitted_at' => now()])->save();

            $this->record($actor, AuditAction::ItemSubmitted, $locked, $before, __(':item sent for approval.', ['item' => $locked->name]));

            return $locked;
        });
    }

    /**
     * Take a waiting listing back to a draft, so its writer can change it
     * before a manager decides (UX-7). It leaves the approval queue, and is
     * sent again like any draft.
     *
     * @throws ValidationException for a listing not waiting for a decision
     */
    public function recall(User $actor, Item $item): Item
    {
        Gate::forUser($actor)->authorize('recall', $item);

        return DB::transaction(function () use ($actor, $item): Item {
            $locked = $this->lockFor($item, ItemStatus::Draft, [ItemStatus::Pending], __('taken back'));
            $before = $locked->item_status;

            $locked->forceFill(['item_status' => ItemStatus::Draft, 'submitted_at' => null])->save();

            $this->record($actor, AuditAction::ItemRecalled, $locked, $before, __(':item taken back to be changed before a decision.', ['item' => $locked->name]));

            return $locked;
        });
    }

    /**
     * Approve a listing waiting for a decision. It is not on sale until it
     * is published. A tour that has already departed is not approved: it is
     * sent back for new dates instead (UX-8).
     *
     * @throws ValidationException for a listing not waiting for a decision, or a tour already departed
     */
    public function approve(User $actor, Item $item): Item
    {
        Gate::forUser($actor)->authorize('decide', $item);

        return DB::transaction(function () use ($actor, $item): Item {
            $locked = $this->lockFor($item, ItemStatus::Approved, [ItemStatus::Pending], __('approved'));
            $this->refuseDeparted($locked);
            $before = $locked->item_status;

            $locked->forceFill([
                'item_status' => ItemStatus::Approved,
                'approved_at' => now(),
                'approved_by' => $actor->id,
            ])->save();

            $this->record($actor, AuditAction::ItemApproved, $locked, $before, __(':item approved.', ['item' => $locked->name]));

            ListingDecided::dispatch($locked);

            return $locked;
        });
    }

    /**
     * Approve a waiting listing and put it on sale in one decision (UX-8),
     * for a manager who would otherwise approve and then publish it. Both
     * steps are recorded, and neither stands unless both do.
     *
     * @throws ValidationException for a listing not waiting for a decision, or a tour already departed
     */
    public function approveAndPublish(User $actor, Item $item): Item
    {
        Gate::forUser($actor)->authorize('publish', $item);

        return DB::transaction(fn (): Item => $this->publish($actor, $this->approve($actor, $item)));
    }

    /**
     * Send a waiting or approved listing back to its writer with a reason,
     * editable again.
     *
     * @param  array<string, mixed>  $input
     *
     * @throws ValidationException for no reason, or a listing that cannot be rejected
     */
    public function reject(User $actor, Item $item, array $input): Item
    {
        Gate::forUser($actor)->authorize('decide', $item);

        $validated = Validator::make($input, ['rejection_reason' => ['required', 'string', 'max:255']], [
            'rejection_reason.required' => __('Tell the writer what to change.'),
        ])->validate();

        return DB::transaction(function () use ($actor, $item, $validated): Item {
            $locked = $this->lockFor($item, ItemStatus::Rejected, [ItemStatus::Pending, ItemStatus::Approved], __('sent back'));
            $before = $locked->item_status;

            $locked->forceFill([
                'item_status' => ItemStatus::Rejected,
                'rejection_reason' => trim($validated['rejection_reason']),
                'rejected_at' => now(),
                'approved_by' => $actor->id,
            ])->save();

            $this->record($actor, AuditAction::ItemRejected, $locked, $before, $locked->rejection_reason);

            ListingDecided::dispatch($locked);

            return $locked;
        });
    }

    /**
     * Put an approved listing on sale, unless it is a tour that has already
     * departed (UX-8).
     *
     * @throws ValidationException for a listing not approved, or a tour already departed
     */
    public function publish(User $actor, Item $item): Item
    {
        Gate::forUser($actor)->authorize('publish', $item);

        return DB::transaction(function () use ($actor, $item): Item {
            $locked = $this->lockFor($item, ItemStatus::Published, [ItemStatus::Approved], __('published'));
            $this->refuseDeparted($locked);
            $before = $locked->item_status;

            $locked->forceFill(['item_status' => ItemStatus::Published, 'published_at' => now()])->save();

            $this->record($actor, AuditAction::ItemPublished, $locked, $before, __(':item published.', ['item' => $locked->name]));

            return $locked;
        });
    }

    /**
     * Take a published listing off sale, back to approved. Bookings already
     * made on it stand.
     *
     * @throws ValidationException for a listing not published
     */
    public function unpublish(User $actor, Item $item): Item
    {
        Gate::forUser($actor)->authorize('publish', $item);

        return DB::transaction(function () use ($actor, $item): Item {
            $locked = $this->lockFor($item, ItemStatus::Approved, [ItemStatus::Published], __('taken off sale'));
            $before = $locked->item_status;

            $locked->forceFill(['item_status' => ItemStatus::Approved, 'published_at' => null])->save();

            $this->record($actor, AuditAction::ItemUnpublished, $locked, $before, __(':item taken off sale.', ['item' => $locked->name]));

            return $locked;
        });
    }

    /**
     * Lock the listing and refuse a step its status does not allow, so a
     * listing someone else just moved is not moved again. Each step names the
     * statuses it starts from, because two steps can end in the same status
     * (approving and unpublishing both end in Approved); the move itself must
     * also be one ItemStatus allows.
     *
     * @param  list<ItemStatus>  $from
     *
     * @throws ValidationException
     */
    private function lockFor(Item $item, ItemStatus $to, array $from, string $verb): Item
    {
        $locked = Item::query()->whereKey($item->id)->lockForUpdate()->firstOrFail();
        $status = $locked->item_status;

        if (! in_array($status, $from, true) || ! in_array($to, $status->allowedTransitions(), true)) {
            throw ValidationException::withMessages([
                'status' => __(':item is :status, so it cannot be :verb.', [
                    'item' => $locked->name,
                    'status' => mb_strtolower($status->label()),
                    'verb' => $verb,
                ]),
            ]);
        }

        return $locked;
    }

    /**
     * Refuse to approve or sell a tour whose departure day has passed: no
     * one could take it. Its writer changes the dates once it is sent back.
     *
     * @throws ValidationException
     */
    private function refuseDeparted(Item $item): void
    {
        $departedOn = $this->readiness->departedOn($item);

        if ($departedOn !== null) {
            throw ValidationException::withMessages([
                'status' => __(':item departed on :date. Send it back so its writer can change the dates.', [
                    'item' => $item->name,
                    'date' => $departedOn->toFormattedDateString(),
                ]),
            ]);
        }
    }

    /**
     * Record one step in the agency's audit log, with the status it moved from.
     */
    private function record(User $actor, AuditAction $action, Item $item, ItemStatus $before, ?string $description): void
    {
        $this->auditRecorder->recordTenantEvent(
            $action,
            $actor,
            $description,
            ['item_status' => ['old' => $before->value, 'new' => $item->item_status->value]],
            $item,
        );
    }
}
