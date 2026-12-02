<?php

use App\Enums\CustomerTransferStatus;
use App\Enums\PlanTier;
use App\Enums\Role;
use App\Models\Booking;
use App\Models\CustomerTransfer;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Support\Facades\Notification;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;

use function Pest\Laravel\actingAs;

beforeEach(function () {
    Notification::fake();
});

/**
 * Open the agency's customers-leaving page as the user, from within the agency.
 */
function customersLeaving(Tenant $tenant, User $user): Testable
{
    tenancy()->initialize($tenant);

    return Livewire::actingAs($user)->test('pages::tenant.customer-transfers');
}

test('a manager opens the customers-leaving page on the agency\'s domain; staff are refused', function () {
    $tenant = tenantOnDomain(tier: PlanTier::Basic);

    actingAs(User::factory()->role(Role::Manager)->for($tenant)->create())
        ->get("http://{$tenant->id}.localhost/customer-transfers")
        ->assertOk()
        ->assertSee('Customers leaving');

    tenancy()->end();

    actingAs(User::factory()->role(Role::Staff)->for($tenant)->create())
        ->get("http://{$tenant->id}.localhost/customer-transfers")
        ->assertForbidden();
});

test('the release dialog lists what the customer still has open, and releasing anyway is refused', function () {
    $leaving = tenantOnDomain(tier: PlanTier::Basic);
    $transfer = CustomerTransfer::factory()->create(['from_tenant_id' => $leaving->id, 'to_tenant_id' => tenantOnDomain()->id]);
    withinTenant($leaving, fn (): Booking => Booking::factory()->create(['customer_id' => $transfer->user_id, 'reference' => 'DGTE-2026-0007']));

    customersLeaving($leaving, User::factory()->role(Role::Manager)->for($leaving)->create())
        ->call('confirmRelease', $transfer->id)
        ->assertSee('They cannot leave yet')
        ->assertSee('DGTE-2026-0007 is waiting for approval.')
        ->call('release')
        ->assertHasErrors('transfer');

    expect($transfer->fresh()?->status)->toBe(CustomerTransferStatus::Pending);
});

test('a manager releases a customer with nothing open', function () {
    $leaving = tenantOnDomain(tier: PlanTier::Basic);
    $joining = tenantOnDomain();
    $transfer = CustomerTransfer::factory()->create(['from_tenant_id' => $leaving->id, 'to_tenant_id' => $joining->id]);

    customersLeaving($leaving, User::factory()->role(Role::Manager)->for($leaving)->create())
        ->call('confirmRelease', $transfer->id)
        ->assertDontSee('They cannot leave yet')
        ->call('release')
        ->assertHasNoErrors();

    expect([$transfer->fresh()?->status, $transfer->customer()->firstOrFail()->tenant_id])->toBe([CustomerTransferStatus::Released, $joining->id]);
});

test('declining from the page needs a reason', function () {
    $leaving = tenantOnDomain(tier: PlanTier::Basic);
    $transfer = CustomerTransfer::factory()->create(['from_tenant_id' => $leaving->id, 'to_tenant_id' => tenantOnDomain()->id]);

    $page = customersLeaving($leaving, User::factory()->role(Role::Manager)->for($leaving)->create())
        ->call('confirmDecline', $transfer->id)
        ->call('decline')
        ->assertHasErrors(['decline_reason' => 'Tell the customer why they cannot move yet.']);

    $page->set('decline_reason', 'Your Kyoto trip is still on.')->call('decline')->assertHasNoErrors();

    expect($transfer->fresh()?->status)->toBe(CustomerTransferStatus::Declined);
});

test('another agency\'s request cannot be opened from this agency\'s page', function () {
    $tenant = tenantOnDomain(tier: PlanTier::Basic);
    $elsewhere = CustomerTransfer::factory()->create(['from_tenant_id' => tenantOnDomain()->id, 'to_tenant_id' => $tenant->id]);

    customersLeaving($tenant, User::factory()->role(Role::Manager)->for($tenant)->create())
        ->call('confirmRelease', $elsewhere->id)
        ->assertNotFound();

    expect($elsewhere->fresh()?->status)->toBe(CustomerTransferStatus::Pending);
});
