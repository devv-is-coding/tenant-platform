<?php

namespace App\Listeners;

use App\Enums\BookingApprovalStatus;
use App\Enums\ItemStatus;
use App\Enums\NotificationType;
use App\Enums\Role;
use App\Events\BookingApproved;
use App\Events\BookingCancelled;
use App\Events\BookingCreated;
use App\Events\BookingRejected;
use App\Events\ChatRequested;
use App\Events\CustomerRegistered;
use App\Events\InvoiceSent;
use App\Events\ListingDecided;
use App\Events\PasswordChanged;
use App\Events\PaymentFailed;
use App\Events\PaymentLinkGenerated;
use App\Events\PaymentReceived;
use App\Events\ProfileUpdated;
use App\Events\RefundApproved;
use App\Events\RefundProcessed;
use App\Events\RefundRejected;
use App\Events\RefundRequested;
use App\Models\Booking;
use App\Models\Notification;
use App\Models\Refund;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;

/**
 * Turns the agency's domain events into its in-app feed: all twelve legacy
 * notification types (P20) and the capstone's four more (CP-9: a booking
 * cancelled, a card payment failed, a password changed, an invoice emailed),
 * each written from its event and never from UI code. Discovered by its
 * `handle*` methods.
 *
 * The customer hears about their own booking, payments and refunds. A new
 * booking waiting on a decision also goes to the agency's active Managers and
 * Admins, for the staff bell; a refund request goes to all its active staff. Every amount is
 * formatted through Money: the legacy once sent a customer the literal text
 * 30.00999999999999801048033987 (defect 2).
 *
 * Written whatever the agency's plan: the `Notifications` feature gates the
 * bell and the app's feed, which read these (TS-6, CU-9), not the writing.
 */
class WriteNotifications
{
    /**
     * A booking the customer made waits for a decider, so both hear of it. One
     * staff made at the desk is approved already (CP-2): the guest is told it
     * is confirmed, and nobody is asked to decide it.
     */
    public function handleBookingCreated(BookingCreated $event): void
    {
        $booking = $event->booking;

        if ($booking->approval_status === BookingApprovalStatus::Approved) {
            $this->notify([$booking->customer_id], NotificationType::BookingCreated, __('A booking :reference for :total was made for you at the desk, and is confirmed. You can pay what is owed now.', [
                'reference' => $booking->reference,
                'total' => $booking->total->format(),
            ]), $booking);

            return;
        }

        $this->notify([$booking->customer_id], NotificationType::BookingCreated, __('We have your booking :reference for :total, and will let you know once it is confirmed.', [
            'reference' => $booking->reference,
            'total' => $booking->total->format(),
        ]), $booking);

        $this->notify($this->deciders(), NotificationType::BookingCreated, __(':customer booked :reference for :total. It is waiting for approval.', [
            'customer' => $booking->customer_name,
            'reference' => $booking->reference,
            'total' => $booking->total->format(),
        ]), $booking);
    }

    public function handleBookingApproved(BookingApproved $event): void
    {
        $booking = $event->booking;

        $this->notify([$booking->customer_id], NotificationType::BookingApproved, __('Your booking :reference is confirmed.', [
            'reference' => $booking->reference,
        ]), $booking);
    }

    public function handleBookingRejected(BookingRejected $event): void
    {
        $booking = $event->booking;

        $this->notify([$booking->customer_id], NotificationType::BookingRejected, $this->withReason(
            __('Your booking :reference was declined.', ['reference' => $booking->reference]),
            $booking->rejection_reason,
        ), $booking);
    }

    public function handlePaymentReceived(PaymentReceived $event): void
    {
        $booking = $event->payment->booking()->firstOrFail();
        $balance = $booking->balance();

        $this->notify([$booking->customer_id], NotificationType::PaymentReceived, $balance->minor > 0
            ? __('We have received your payment of :amount for :reference. Balance due: :balance.', [
                'amount' => $event->payment->amount->format(),
                'reference' => $booking->reference,
                'balance' => $balance->format(),
            ])
            : __('We have received your payment of :amount. :reference is paid in full.', [
                'amount' => $event->payment->amount->format(),
                'reference' => $booking->reference,
            ]), $booking);
    }

    public function handlePaymentLinkGenerated(PaymentLinkGenerated $event): void
    {
        $this->notify([$event->booking->customer_id], NotificationType::PaymentLinkGenerated, __('Your payment link for the :balance balance of :reference is ready.', [
            'balance' => $event->balance->format(),
            'reference' => $event->booking->reference,
        ]), $event->booking);
    }

    /**
     * The customer hears that their booking was called off, and why (CP-9,
     * as in the capstone).
     */
    public function handleBookingCancelled(BookingCancelled $event): void
    {
        $this->notify([$event->booking->customer_id], NotificationType::BookingCancelled, $this->withReason(
            __('Your booking :reference was cancelled.', ['reference' => $event->booking->reference]),
            $event->reason,
        ), $event->booking);
    }

    /**
     * The customer hears that a card payment did not go through (CP-9).
     */
    public function handlePaymentFailed(PaymentFailed $event): void
    {
        $this->notify([$event->booking->customer_id], NotificationType::PaymentFailed, __('Your card payment for :reference did not go through. Try again, or use another way to pay.', [
            'reference' => $event->booking->reference,
        ]), $event->booking);
    }

    /**
     * The customer hears that their booking's invoice was emailed (CP-9).
     */
    public function handleInvoiceSent(InvoiceSent $event): void
    {
        $this->notify([$event->booking->customer_id], NotificationType::InvoiceSent, __('The invoice for :reference was sent to :email.', [
            'reference' => $event->booking->reference,
            'email' => $event->email,
        ]), $event->booking);
    }

    /**
     * A refund request goes to all the agency's staff, not only those who
     * decide it (CP-6, as in the capstone): the desk is who the customer calls.
     */
    public function handleRefundRequested(RefundRequested $event): void
    {
        $booking = $this->bookingOf($event->refund);

        $this->notify($this->staff(), NotificationType::RefundRequested, $this->withReason(
            __(':amount refund asked for on :reference.', ['amount' => $event->refund->amount->format(), 'reference' => $booking->reference]),
            $event->refund->reason,
        ), $booking);
    }

    public function handleRefundApproved(RefundApproved $event): void
    {
        $booking = $this->bookingOf($event->refund);

        $this->notify([$booking->customer_id], NotificationType::RefundApproved, __('Your refund of :amount on :reference was approved.', [
            'amount' => $event->refund->amount->format(),
            'reference' => $booking->reference,
        ]), $booking);
    }

    public function handleRefundRejected(RefundRejected $event): void
    {
        $booking = $this->bookingOf($event->refund);

        $this->notify([$booking->customer_id], NotificationType::RefundRejected, $this->withReason(
            __('Your refund request on :reference was declined.', ['reference' => $booking->reference]),
            $event->refund->decision_reason,
        ), $booking);
    }

    public function handleRefundProcessed(RefundProcessed $event): void
    {
        $booking = $this->bookingOf($event->refund);

        $this->notify([$booking->customer_id], NotificationType::RefundProcessed, __(':amount has been refunded on :reference.', [
            'amount' => $event->refund->amount->format(),
            'reference' => $booking->reference,
        ]), $booking);
    }

    public function handleListingDecided(ListingDecided $event): void
    {
        $item = $event->item;

        if ($item->created_by === null) {
            return;
        }

        $this->notify([$item->created_by], NotificationType::Approval, $item->item_status === ItemStatus::Rejected
            ? $this->withReason(__(':item was sent back to you.', ['item' => $item->name]), $item->rejection_reason)
            : __(':item was approved.', ['item' => $item->name]), $item);
    }

    public function handleCustomerRegistered(CustomerRegistered $event): void
    {
        $this->notify([$event->customer->id], NotificationType::UserRegistered, __('Welcome, :name! Your account has been created.', [
            'name' => $event->customer->first_name,
        ]), $event->customer);
    }

    public function handleProfileUpdated(ProfileUpdated $event): void
    {
        $this->notify([$event->user->id], NotificationType::ProfileUpdated, __('Your profile details were changed. If this was not you, contact the agency.'), $event->user);
    }

    /**
     * The user hears that their password changed, in case it was not them
     * (CP-9, as in the capstone).
     */
    /**
     * A customer asking to chat goes to all the agency's active staff: any
     * of them can take it.
     */
    public function handleChatRequested(ChatRequested $event): void
    {
        $chat = $event->chat;
        $customer = User::query()->find($chat->customer_id);

        $this->notify($this->staff(), NotificationType::ChatRequested, __(':customer wants to chat: “:message”', [
            'customer' => $customer->full_name ?? __('A customer'),
            'message' => Str::limit($chat->opening_message, 120),
        ]), $chat);
    }

    public function handlePasswordChanged(PasswordChanged $event): void
    {
        $this->notify([$event->user->id], NotificationType::PasswordChanged, __('Your password was changed. If this was not you, contact the agency.'), $event->user);
    }

    /**
     * Write one notification per recipient, into the current agency's feed.
     * Outside an agency there is no feed to write to.
     *
     * @param  iterable<int>  $userIds
     */
    private function notify(iterable $userIds, NotificationType $type, string $message, ?Model $subject): void
    {
        if (tenant() === null) {
            return;
        }

        foreach (collect($userIds)->unique() as $userId) {
            Notification::query()->create([
                'user_id' => $userId,
                'notification_type' => $type,
                'title' => $type->label(),
                'message' => $message,
                'subject_type' => $subject?->getMorphClass(),
                'subject_id' => $subject?->getKey(),
            ]);
        }
    }

    /**
     * The agency's active Managers and Admins, who decide bookings and refunds.
     *
     * @return array<int, int>
     */
    private function deciders(): array
    {
        return $this->activeMembers(Role::Admin, Role::Manager);
    }

    /**
     * The agency's active staff of every role: its Staff, Managers and Admins.
     *
     * @return array<int, int>
     */
    private function staff(): array
    {
        return $this->activeMembers(Role::Admin, Role::Manager, Role::Staff);
    }

    /**
     * The ids of the agency's active members in the roles, oldest first.
     *
     * @return array<int, int>
     */
    private function activeMembers(Role ...$roles): array
    {
        return User::query()
            ->where('tenant_id', tenant()?->getTenantKey())
            ->whereIn('role', $roles)
            ->where('is_active', true)
            ->orderBy('id')
            ->get(['id'])
            ->map(fn (User $user): int => $user->id)
            ->all();
    }

    private function bookingOf(Refund $refund): Booking
    {
        return Booking::query()->whereKey($refund->booking_id)->firstOrFail();
    }

    private function withReason(string $message, ?string $reason): string
    {
        return $reason === null || trim($reason) === '' ? $message : $message.' '.__('Reason: :reason', ['reason' => trim($reason)]);
    }
}
