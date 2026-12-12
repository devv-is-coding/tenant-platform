<?php

use App\Enums\BookingApprovalStatus;
use App\Enums\PlanTier;
use App\Enums\Role;
use App\Models\Booking;
use App\Models\CheckIn;
use App\Models\ItineraryStop;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Fulfilment\FulfilmentService;
use App\Services\Fulfilment\QrTokenSigner;

use function Pest\Laravel\travel;
use function Pest\Laravel\travelTo;

/**
 * A customer signed in to the app of an agency on the given tier, with an
 * approved booking on a tour, the tour's stop, and the code the guide's
 * device shows there for the given stop time (now when none).
 *
 * @return array{Tenant, string, Booking, ItineraryStop, string}
 */
function touringCustomer(?PlanTier $tier = PlanTier::Basic, ?string $stopTime = null): array
{
    $agency = tenantOnDomain(tier: $tier);
    $customer = User::factory()->role(Role::Customer)->for($agency)->create();
    $token = $customer->createToken('Pixel 8', ['agency:'.$agency->id])->plainTextToken;

    [$booking, $stop, $code] = withinTenant($agency, function () use ($customer, $stopTime): array {
        $stop = tourStop();

        return [approvedBookingOn($stop, $customer), $stop, app(QrTokenSigner::class)->forStop($stop, $stopTime === null ? null : now()->parse($stopTime))];
    });

    return [$agency, $token, $booking, $stop, $code];
}

test('a customer checks in at a tour stop with the code they scanned, at the stop time it carries', function () {
    travelTo('2026-12-02 09:40:00');
    [$agency, $token, $booking, $stop, $code] = touringCustomer(stopTime: '2026-12-02 13:30:00');

    callApi($agency, 'POST', 'check-ins', ['booking' => 'DGTE-2026-0002', 'code' => $code], $token)
        ->assertCreated()
        ->assertExactJson(['data' => [
            'stop' => 'Tokyo',
            'booking' => 'DGTE-2026-0002',
            'checked_in_at' => '2026-12-02T13:30:00+00:00',
        ]]);

    expect(withinTenant($agency, fn (): array => CheckIn::query()->get(['booking_id', 'itinerary_stop_id'])->toArray()))
        ->toBe([['booking_id' => $booking->id, 'itinerary_stop_id' => $stop->id]]);
});

test('the same group\'s code checks in each booking once', function () {
    travelTo('2026-12-02 09:40:00');
    [$agency, $token, , , $code] = touringCustomer();

    callApi($agency, 'POST', 'check-ins', ['booking' => 'DGTE-2026-0002', 'code' => $code], $token)->assertCreated();
    callApi($agency, 'POST', 'check-ins', ['booking' => 'DGTE-2026-0002', 'code' => $code], $token)
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['qr' => 'You already checked in at Tokyo.']);
});

test('a code scanned after its five minutes is refused', function () {
    travelTo('2026-12-02 09:40:00');
    [$agency, $token, , , $code] = touringCustomer();
    travel(5)->minutes();

    callApi($agency, 'POST', 'check-ins', ['booking' => 'DGTE-2026-0002', 'code' => $code], $token)
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['qr' => 'This QR code has expired. Scan a fresh one.']);
});

test('another customer\'s booking is not found', function () {
    travelTo('2026-12-02 09:40:00');
    [$agency, , , , $code] = touringCustomer();
    $stranger = User::factory()->role(Role::Customer)->for($agency)->create();
    $strangerToken = $stranger->createToken('Pixel 8', ['agency:'.$agency->id])->plainTextToken;

    callApi($agency, 'POST', 'check-ins', ['booking' => 'DGTE-2026-0002', 'code' => $code], $strangerToken)->assertNotFound();

    expect(withinTenant($agency, fn (): int => CheckIn::query()->count()))->toBe(0);
});

test('checking in needs a signed-in customer, the booking and the code', function () {
    [$agency, $token, , , $code] = touringCustomer();

    callApi($agency, 'POST', 'check-ins', ['booking' => 'DGTE-2026-0002', 'code' => $code])->assertUnauthorized();
    callApi($agency, 'POST', 'check-ins', [], $token)
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['booking', 'code']);
});

test('without QR check-in in the plan the app cannot check in', function () {
    [$agency, $token, , , $code] = touringCustomer(tier: null);

    callApi($agency, 'POST', 'check-ins', ['booking' => 'DGTE-2026-0002', 'code' => $code], $token)
        ->assertForbidden()
        ->assertJsonPath('error.code', 'feature_not_in_plan');
});

test('the app shows the booking\'s code, which checks the guest in when staff scan it', function () {
    travelTo('2026-12-02 09:40:00');
    [$agency, $token, $booking] = touringCustomer();
    $staff = User::factory()->role(Role::Staff)->for($agency)->create();

    $qr = callApi($agency, 'GET', "bookings/{$booking->reference}/qr", token: $token)
        ->assertOk()
        ->assertJsonPath('data.expires_at', now()->addMinutes(10)->toIso8601String())
        ->json('data.code');

    $checkIn = withinTenant($agency, fn (): CheckIn => app(FulfilmentService::class)->checkInWithBookingQr($qr, $staff));

    expect($checkIn->booking_id)->toBe($booking->id);
});

test('a booking not approved has no code, nor another customer\'s', function () {
    [$agency, $token, $booking] = touringCustomer();
    $stranger = User::factory()->role(Role::Customer)->for($agency)->create();

    callApi($agency, 'GET', "bookings/{$booking->reference}/qr", token: $stranger->createToken('iPad', ['agency:'.$agency->id])->plainTextToken)
        ->assertNotFound();

    withinTenant($agency, fn () => $booking->forceFill(['approval_status' => BookingApprovalStatus::Pending])->save());

    callApi($agency, 'GET', "bookings/{$booking->reference}/qr", token: $token)
        ->assertConflict()
        ->assertJsonPath('error.code', 'qr_unavailable');
});

test('without QR check-in in the plan the app has no booking code', function () {
    [$agency, $token, $booking] = touringCustomer(tier: null);

    callApi($agency, 'GET', "bookings/{$booking->reference}/qr", token: $token)
        ->assertForbidden()
        ->assertJsonPath('error.feature', 'qr_check_in');
});
