<?php

use App\Enums\FulfilmentStatus;
use App\Enums\PlanTier;
use App\Enums\Role;
use App\Models\Booking;
use App\Models\CheckIn;
use App\Models\Item;
use App\Models\ItineraryStop;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Fulfilment\QrTokenSigner;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;

use function Pest\Laravel\actingAs;
use function Pest\Laravel\travel;

/**
 * Open the desk scanner as the user, from within the agency.
 */
function deskScanner(Tenant $tenant, User $user): Testable
{
    tenancy()->initialize($tenant);

    return Livewire::actingAs($user)->test('pages::tenant.check-in.scan');
}

/**
 * An approved booking at the agency and the code its guest's app would show.
 *
 * @return array{0: Booking, 1: string}
 */
function bookingWithCode(Tenant $tenant, string $reference = 'DGTE-2026-0007'): array
{
    return withinTenant($tenant, function () use ($reference): array {
        $booking = Booking::factory()->approved()->create(['reference' => $reference]);

        return [$booking, app(QrTokenSigner::class)->forBooking($booking)];
    });
}

test('the check-in pages are part of QR check-in: an agency without it is refused them', function (?PlanTier $tier, int $status) {
    $tenant = tenantOnDomain(tier: $tier);
    $staff = User::factory()->role(Role::Staff)->for($tenant)->create();

    foreach (['check-in', 'check-in/stops'] as $page) {
        actingAs($staff)->get("http://{$tenant->id}.localhost/{$page}")->assertStatus($status);
        tenancy()->end();
    }
})->with([
    'on Basic' => [PlanTier::Basic, 200],
    'with no plan' => [null, 403],
]);

test('scanning a guest\'s booking code checks them in and records who scanned', function () {
    $tenant = tenantOnDomain(tier: PlanTier::Basic);
    $staff = User::factory()->role(Role::Staff)->for($tenant)->create();
    [$booking, $code] = bookingWithCode($tenant);

    deskScanner($tenant, $staff)
        ->set('code', $code)
        ->call('scan')
        ->assertHasNoErrors()
        ->assertSee('DGTE-2026-0007 is checked in.');

    expect([$booking->fresh()?->fulfilment_status, CheckIn::query()->sole()->recorded_by])->toBe([FulfilmentStatus::CheckedIn, $staff->id]);
});

test('another agency\'s booking code is refused at this desk', function () {
    $dumaguete = tenantOnDomain(tier: PlanTier::Basic);
    [, $tanjayCode] = bookingWithCode(tenantOnDomain(tier: PlanTier::Basic), 'TANJ-2026-0001');

    deskScanner($dumaguete, User::factory()->role(Role::Staff)->for($dumaguete)->create())
        ->set('code', $tanjayCode)
        ->call('scan')
        ->assertHasErrors(['qr' => 'This QR code is not valid here.']);

    expect(CheckIn::query()->count())->toBe(0);
});

test('a code scanned twice checks in once', function () {
    $tenant = tenantOnDomain(tier: PlanTier::Basic);
    [, $code] = bookingWithCode($tenant);

    deskScanner($tenant, User::factory()->role(Role::Staff)->for($tenant)->create())
        ->set('code', $code)->call('scan')->assertHasNoErrors()
        ->set('code', $code)->call('scan')->assertHasErrors(['qr' => 'DGTE-2026-0007 is already checked in.']);

    expect(CheckIn::query()->count())->toBe(1);
});

test('the guide\'s page shows the chosen stop\'s code, signed again as time passes', function () {
    $tenant = tenantOnDomain(tier: PlanTier::Basic);
    $stop = withinTenant($tenant, fn (): ItineraryStop => ItineraryStop::factory()->for(Item::factory()->published())->create(['location' => 'Sapporo']));
    tenancy()->initialize($tenant);

    $page = Livewire::actingAs(User::factory()->role(Role::Staff)->for($tenant)->create())
        ->test('pages::tenant.check-in.stop-codes')
        ->set('tour', (string) $stop->item_id)
        ->set('stop', (string) $stop->id)
        ->assertSee('Sapporo')
        ->assertSeeHtml('<svg');

    $first = $page->instance()->codeSvg();
    travel(25)->seconds();

    expect($page->instance()->codeSvg())->not->toBe($first);
});
