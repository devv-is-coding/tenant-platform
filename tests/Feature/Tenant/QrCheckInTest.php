<?php

use App\Enums\FulfilmentStatus;
use App\Enums\PlanTier;
use App\Enums\Role;
use App\Models\Booking;
use App\Models\CheckIn;
use App\Models\Item;
use App\Models\ItineraryStop;
use App\Models\Media;
use App\Models\Option;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Fulfilment\FulfilmentService;
use App\Services\Fulfilment\QrTokenSigner;
use Illuminate\Validation\ValidationException;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;

use function Pest\Laravel\actingAs;
use function Pest\Laravel\travel;
use function Pest\Laravel\travelTo;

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

/**
 * Open a tour stop's full-screen QR as the user, from within the agency, with
 * the stop time in the link when one is given.
 */
function stopQr(Tenant $tenant, User $user, ItineraryStop $stop, ?int $stopTime = null): Testable
{
    tenancy()->initialize($tenant);

    return Livewire::withQueryParams($stopTime === null ? [] : ['at' => (string) $stopTime])
        ->actingAs($user)
        ->test('pages::tenant.check-in.stop-qr', ['stop' => $stop]);
}

test('the guide picks a stop and generates its QR in a new page, with no code on the picking page', function () {
    $tenant = tenantOnDomain(tier: PlanTier::Basic);
    $stop = withinTenant($tenant, fn (): ItineraryStop => ItineraryStop::factory()->for(Item::factory()->published())->create(['location' => 'Sapporo']));
    tenancy()->initialize($tenant);

    Livewire::actingAs(User::factory()->role(Role::Staff)->for($tenant)->create())
        ->test('pages::tenant.check-in.stop-codes')
        ->set('tour', (string) $stop->item_id)
        ->set('stop', (string) $stop->id)
        ->assertSee('Sapporo')
        ->assertSee('Stop time')
        ->assertSeeHtml('data-test="generate-qr"')
        ->assertSee(route('tenant.check-in.stops.qr', $stop), false)
        ->assertDontSeeHtml('data-test="stop-qr"');
});

test('the stop\'s QR page signs one code for five minutes, for the stop time in the link', function () {
    travelTo('2026-12-10 09:00:00');
    $tenant = tenantOnDomain(tier: PlanTier::Basic);
    $stop = withinTenant($tenant, fn (): ItineraryStop => ItineraryStop::factory()->for(Item::factory()->published())->create(['location' => 'Sapporo']));
    $stopTime = now()->addHours(2)->getTimestamp();

    $page = stopQr($tenant, User::factory()->role(Role::Staff)->for($tenant)->create(), $stop, $stopTime)
        ->assertSee('Sapporo')
        ->assertSeeHtml('<svg')
        ->assertSeeHtml('data-test="countdown">5:00</div>')
        ->assertSet('stopTime', $stopTime);

    $code = app(QrTokenSigner::class)->stopFrom($page->get('code'));
    travel(5)->minutes();

    expect($code->stopId)->toBe($stop->id)
        ->and($code->stopTime->getTimestamp())->toBe($stopTime)
        ->and(fn () => app(QrTokenSigner::class)->stopFrom($page->get('code')))->toThrow(ValidationException::class, 'This QR code has expired. Scan a fresh one.');
});

test('the stop\'s QR page uses now when the link names no stop time, and refuses one more than 12 hours away', function () {
    travelTo('2026-12-10 09:00:00');
    $tenant = tenantOnDomain(tier: PlanTier::Basic);
    $staff = User::factory()->role(Role::Staff)->for($tenant)->create();
    $stop = withinTenant($tenant, fn (): ItineraryStop => ItineraryStop::factory()->create());

    stopQr($tenant, $staff, $stop)->assertSet('stopTime', now()->getTimestamp());

    stopQr($tenant, $staff, $stop, now()->addHours(13)->getTimestamp())->assertStatus(422);
});

test('the stop\'s QR page counts the guests who checked in there since it opened', function () {
    $tenant = tenantOnDomain(tier: PlanTier::Basic);
    $customer = User::factory()->role(Role::Customer)->for($tenant)->create();
    $stop = withinTenant($tenant, fn (): ItineraryStop => tourStop());
    $page = stopQr($tenant, User::factory()->role(Role::Staff)->for($tenant)->create(), $stop)
        ->assertSeeHtml('0 guests checked in.');

    app(FulfilmentService::class)->checkInAtStop(approvedBookingOn($stop, $customer), $page->get('code'), $customer);

    $page->call('$refresh')->assertSee('1 guest checked in.');
});

test('once the code runs out the page shows the agency\'s published listings, and not before', function () {
    $tenant = tenantOnDomain(tier: PlanTier::Basic);
    $stop = withinTenant($tenant, function (): ItineraryStop {
        $published = Item::factory()->published()->create(['name' => 'Apo Island Dive']);
        Media::factory()->featured()->for($published)->create();
        Option::factory()->for($published)->create(['price_minor' => 250000]);
        Media::factory()->featured()->for(Item::factory()->create(['name' => 'Draft Getaway']))->create();

        return ItineraryStop::factory()->for($published)->create();
    });

    $page = stopQr($tenant, User::factory()->role(Role::Staff)->for($tenant)->create(), $stop)
        ->call('showShowcase')
        ->assertSet('showingShowcase', false);

    travel(5)->minutes();

    $page->call('showShowcase')
        ->assertSet('showingShowcase', true)
        ->assertSeeHtml('data-test="showcase"')
        ->assertSee('Apo Island Dive')
        ->assertSee('From ₱2,500.00')
        ->assertDontSee('Draft Getaway')
        ->assertSee('New code for this stop');
});

test('the stop\'s QR page is for staff with QR check-in only', function (Role $role, ?PlanTier $tier, int $status) {
    $tenant = tenantOnDomain(tier: $tier);
    $stop = withinTenant($tenant, fn (): ItineraryStop => ItineraryStop::factory()->create());

    actingAs(User::factory()->role($role)->for($tenant)->create())
        ->get("http://{$tenant->id}.localhost/check-in/stops/{$stop->id}/qr")
        ->assertStatus($status);
})->with([
    'staff on Basic' => [Role::Staff, PlanTier::Basic, 200],
    'staff with no plan' => [Role::Staff, null, 403],
    'a customer' => [Role::Customer, PlanTier::Basic, 403],
]);
