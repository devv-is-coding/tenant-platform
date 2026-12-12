<?php

use App\Enums\NotificationType;
use App\Enums\PlanTier;
use App\Enums\Role;
use App\Models\Booking;
use App\Models\Notification;
use App\Models\User;

beforeEach(function () {
    $this->agency = tenantOnDomain(tier: PlanTier::Basic);
    $this->customer = User::factory()->role(Role::Customer)->for($this->agency)->create();
    $this->token = $this->customer->createToken('Pixel 8', ['agency:'.$this->agency->id])->plainTextToken;
});

test('a customer sees their own feed, newest first, with the unread count', function () {
    [$booking, $older, $newer] = withinTenant($this->agency, function (): array {
        $booking = Booking::factory()->create(['customer_id' => $this->customer->id]);

        return [
            $booking,
            Notification::factory()->create(['user_id' => $this->customer->id, 'is_read' => true, 'read_at' => now()]),
            Notification::factory()->create([
                'user_id' => $this->customer->id,
                'notification_type' => NotificationType::BookingApproved,
                'title' => NotificationType::BookingApproved->label(),
                'message' => "Your booking {$booking->reference} is confirmed.",
                'subject_type' => 'booking',
                'subject_id' => $booking->id,
            ]),
            Notification::factory()->create(),
        ];
    });

    callApi($this->agency, 'GET', 'notifications', token: $this->token)
        ->assertOk()
        ->assertJsonCount(2, 'data')
        ->assertJsonPath('data.0.id', $newer->id)
        ->assertJsonPath('data.0.type', 'booking_approved')
        ->assertJsonPath('data.0.booking_reference', $booking->reference)
        ->assertJsonPath('data.0.read', false)
        ->assertJsonPath('data.1.id', $older->id)
        ->assertJsonPath('data.1.booking_reference', null)
        ->assertJsonPath('meta.unread_count', 1)
        ->assertJsonPath('meta.total', 2);
});

test('a customer marks one entry read, or all of them, and never someone else\'s', function () {
    [$first, $theirs] = withinTenant($this->agency, function (): array {
        $first = Notification::factory()->create(['user_id' => $this->customer->id]);
        Notification::factory()->create(['user_id' => $this->customer->id]);

        return [$first, Notification::factory()->create()];
    });

    callApi($this->agency, 'POST', "notifications/{$first->id}/read", token: $this->token)
        ->assertOk()
        ->assertJsonPath('data.read', true);
    callApi($this->agency, 'POST', "notifications/{$theirs->id}/read", token: $this->token)->assertNotFound();
    callApi($this->agency, 'GET', 'notifications', token: $this->token)->assertJsonPath('meta.unread_count', 1);

    callApi($this->agency, 'POST', 'notifications/read-all', token: $this->token)->assertNoContent();

    callApi($this->agency, 'GET', 'notifications', token: $this->token)->assertJsonPath('meta.unread_count', 0);
    expect(withinTenant($this->agency, fn (): bool => $theirs->fresh()?->is_read ?? true))->toBeFalse();
});

test('a customer who moved here sees this agency\'s feed, not the old one\'s', function () {
    $tanjay = tenantOnDomain(tier: PlanTier::Basic);
    $moved = User::factory()->role(Role::Customer)->for($tanjay)->create();
    withinTenant($tanjay, fn () => Notification::factory()->create(['user_id' => $moved->id, 'message' => 'From Tanjay']));
    $moved->forceFill(['tenant_id' => $this->agency->id])->save();
    withinTenant($this->agency, fn () => Notification::factory()->create(['user_id' => $moved->id, 'message' => 'Welcome here']));

    callApi($this->agency, 'GET', 'notifications', token: $moved->createToken('Pixel 8', ['agency:'.$this->agency->id])->plainTextToken)
        ->assertOk()
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.message', 'Welcome here');
});

test('without the plan\'s notifications there is no feed', function () {
    $this->agency->subscriptions()->delete();

    callApi($this->agency, 'GET', 'notifications', token: $this->token)
        ->assertForbidden()
        ->assertJsonPath('error.feature', 'notifications');
});
