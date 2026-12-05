<?php

use App\Enums\InventoryBatchReason;
use App\Enums\PlanTier;
use App\Enums\Role;
use App\Models\InventoryBatch;
use App\Models\Item;
use App\Models\Option;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Booking\BookingDraftLine;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;

use function Pest\Laravel\actingAs;
use function Pest\Laravel\travelTo;

/**
 * Open an option's stock page on the month as the user, from within the agency.
 */
function stockPage(Tenant $tenant, User $user, Option $option, string $month = '2026-12'): Testable
{
    tenancy()->initialize($tenant);

    return Livewire::withQueryParams(['month' => $month])
        ->actingAs($user)
        ->test('pages::tenant.catalog.inventory', ['listing' => $option->item_id, 'option' => $option->id]);
}

/**
 * What the calendar shows left on each of the given nights.
 *
 * @param  list<string>  $nights
 * @return array<string, int>
 */
function leftOn(Testable $page, array $nights): array
{
    return collect($page->instance()->calendar)
        ->filter()
        ->filter(fn (array $day): bool => in_array($day['night']->toDateString(), $nights, true))
        ->mapWithKeys(fn (array $day): array => [$day['night']->toDateString() => $day['available']])
        ->all();
}

test('staff open an option\'s stock on the agency\'s domain', function () {
    $tenant = tenantOnDomain(tier: PlanTier::Basic);
    $room = withinTenant($tenant, fn (): Option => bookableRoom(5));

    actingAs(User::factory()->role(Role::Staff)->for($tenant)->create())
        ->get("http://{$tenant->id}.localhost/catalog/{$room->item_id}/options/{$room->id}/stock")
        ->assertOk()
        ->assertSee('Stock of');
});

test('a correction for some nights takes units off those nights on the calendar, and records who added it', function () {
    $tenant = tenantOnDomain(tier: PlanTier::Basic);
    $staff = User::factory()->role(Role::Staff)->for($tenant)->create();
    $room = withinTenant($tenant, fn (): Option => bookableRoom(5));

    $page = stockPage($tenant, $staff, $room)
        ->call('openBatch')
        ->set(['reason' => InventoryBatchReason::Correction->value, 'quantity' => '2', 'effective_from' => '2026-12-10', 'effective_to' => '2026-12-11'])
        ->call('addBatch')
        ->assertHasNoErrors();

    expect(leftOn($page, ['2026-12-09', '2026-12-10', '2026-12-11', '2026-12-12']))->toBe(['2026-12-09' => 5, '2026-12-10' => 3, '2026-12-11' => 3, '2026-12-12' => 5])
        ->and(InventoryBatch::query()->latest('id')->firstOrFail()->only(['quantity', 'added_by']))->toBe(['quantity' => -2, 'added_by' => $staff->id]);
});

test('a batch that ends before it starts is refused', function () {
    $tenant = tenantOnDomain(tier: PlanTier::Basic);
    $room = withinTenant($tenant, fn (): Option => bookableRoom(5));

    stockPage($tenant, User::factory()->role(Role::Staff)->for($tenant)->create(), $room)
        ->call('openBatch')
        ->set(['reason' => InventoryBatchReason::SeasonalAddition->value, 'quantity' => '3', 'effective_from' => '2026-12-20', 'effective_to' => '2026-12-10'])
        ->call('addBatch')
        ->assertHasErrors(['effective_to' => 'The batch must end on or after the day it starts.']);
});

test('without Inventory in its plan the calendar stays readable, but no stock is added', function () {
    $tenant = tenantOnDomain(tier: null);
    $room = withinTenant($tenant, fn (): Option => bookableRoom(5));

    $page = stockPage($tenant, User::factory()->role(Role::Staff)->for($tenant)->create(), $room)
        ->assertOk()
        ->assertSee('You can view these records, but not add or change them.');

    expect(leftOn($page, ['2026-12-01']))->toBe(['2026-12-01' => 5]);

    $page->call('openBatch')->assertForbidden();
});

test('an unlimited option has no stock page', function () {
    $tenant = tenantOnDomain(tier: PlanTier::Basic);
    $visa = withinTenant($tenant, fn (): Option => Option::factory()->unlimited()->for(Item::factory()->visa())->create());

    stockPage($tenant, User::factory()->role(Role::Staff)->for($tenant)->create(), $visa)->assertNotFound();
});

/**
 * A room of five with three of them booked for the nights of 10 and 11
 * December. Call inside the agency.
 */
function roomWithThreeHeld(Tenant $tenant): Option
{
    $room = bookableRoom(5);
    bookFor(User::factory()->role(Role::Customer)->for($tenant)->create(), [new BookingDraftLine($room->id, quantity: 3, stay: stay('2026-12-10', '2026-12-12'))]);

    return $room;
}

test('a correction that would leave fewer units than bookings hold is refused, naming the nights', function () {
    travelTo('2026-12-01 09:00:00');
    $tenant = tenantOnDomain(tier: PlanTier::Basic);
    $room = withinTenant($tenant, fn (): Option => roomWithThreeHeld($tenant));

    $page = stockPage($tenant, User::factory()->role(Role::Staff)->for($tenant)->create(), $room)
        ->call('openBatch')
        ->set(['reason' => InventoryBatchReason::Correction->value, 'quantity' => '3', 'effective_from' => '2026-12-10', 'effective_to' => '2026-12-11'])
        ->call('addBatch');

    expect($page->errors()->first('quantity'))->toBe('Bookings already hold units on these dates, so at most 2 units can be taken away: 10 Dec 2026 (3 held, 2 would be left); 11 Dec 2026 (3 held, 2 would be left).');
    expect(InventoryBatch::query()->count())->toBe(1);
});

test('a correction that leaves exactly what bookings hold is accepted', function () {
    travelTo('2026-12-01 09:00:00');
    $tenant = tenantOnDomain(tier: PlanTier::Basic);
    $room = withinTenant($tenant, fn (): Option => roomWithThreeHeld($tenant));

    $page = stockPage($tenant, User::factory()->role(Role::Staff)->for($tenant)->create(), $room)
        ->call('openBatch')
        ->set(['reason' => InventoryBatchReason::Maintenance->value, 'quantity' => '2', 'effective_from' => '2026-12-10', 'effective_to' => '2026-12-11'])
        ->call('addBatch')
        ->assertHasNoErrors();

    expect(leftOn($page, ['2026-12-10', '2026-12-11']))->toBe(['2026-12-10' => 0, '2026-12-11' => 0]);
});

test('a correction on nights no booking holds may take every unit away', function () {
    travelTo('2026-12-01 09:00:00');
    $tenant = tenantOnDomain(tier: PlanTier::Basic);
    $room = withinTenant($tenant, fn (): Option => roomWithThreeHeld($tenant));

    $page = stockPage($tenant, User::factory()->role(Role::Staff)->for($tenant)->create(), $room)
        ->call('openBatch')
        ->set(['reason' => InventoryBatchReason::Correction->value, 'quantity' => '5', 'effective_from' => '2026-12-20', 'effective_to' => '2026-12-21'])
        ->call('addBatch')
        ->assertHasNoErrors();

    expect(leftOn($page, ['2026-12-10', '2026-12-20']))->toBe(['2026-12-10' => 2, '2026-12-20' => 0]);
});

test('a correction for good is refused when it would take the stock below none', function () {
    $tenant = tenantOnDomain(tier: PlanTier::Basic);
    $room = withinTenant($tenant, fn (): Option => bookableRoom(5));

    stockPage($tenant, User::factory()->role(Role::Staff)->for($tenant)->create(), $room)
        ->call('openBatch')
        ->set(['reason' => InventoryBatchReason::Correction->value, 'quantity' => '6'])
        ->call('addBatch')
        ->assertHasErrors(['quantity' => 'There are only 5 units to take away over these dates.']);

    expect(InventoryBatch::query()->count())->toBe(1);
});
