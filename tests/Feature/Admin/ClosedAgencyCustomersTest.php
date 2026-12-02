<?php

use App\Enums\CustomerTransferStatus;
use App\Enums\TenantStatus;
use App\Models\Booking;
use App\Models\CustomerTransfer;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Support\Facades\Notification;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;

beforeEach(function () {
    Notification::fake();
});

/**
 * Open the agency's console page as a new super admin.
 */
function closedAgencyPage(Tenant $tenant): Testable
{
    return Livewire::actingAs(User::factory()->superAdmin()->create())
        ->test('pages::admin.tenants.show', ['tenant' => $tenant]);
}

test('a super admin releases a closed agency\'s customer from its page', function () {
    $closed = tenantOnDomain(TenantStatus::Closed);
    $joining = tenantOnDomain();
    $transfer = CustomerTransfer::factory()->create(['from_tenant_id' => $closed->id, 'to_tenant_id' => $joining->id]);

    closedAgencyPage($closed)
        ->assertSee('Customers asking to leave')
        ->call('confirmReleaseCustomer', $transfer->id)
        ->call('releaseCustomer')
        ->assertHasNoErrors();

    expect([$transfer->fresh()?->status, $transfer->customer()->firstOrFail()->tenant_id])->toBe([CustomerTransferStatus::Released, $joining->id]);
});

test('the release is refused, with what is open, while the customer has business open with the closed agency', function () {
    $closed = tenantOnDomain(TenantStatus::Closed);
    $transfer = CustomerTransfer::factory()->create(['from_tenant_id' => $closed->id, 'to_tenant_id' => tenantOnDomain()->id]);
    withinTenant($closed, fn (): Booking => Booking::factory()->approved()->paid()->create(['customer_id' => $transfer->user_id, 'reference' => 'DGTE-2026-0007']));

    closedAgencyPage($closed)
        ->call('confirmReleaseCustomer', $transfer->id)
        ->call('releaseCustomer')
        ->assertHasErrors('transfer')
        ->assertSee('DGTE-2026-0007 is booked and its trip is not over.');

    expect($transfer->fresh()?->status)->toBe(CustomerTransferStatus::Pending);
});

test('an agency that is not closed shows no customers to release', function () {
    $active = tenantOnDomain();
    $transfer = CustomerTransfer::factory()->create(['from_tenant_id' => $active->id, 'to_tenant_id' => tenantOnDomain()->id]);

    closedAgencyPage($active)
        ->assertDontSee('Customers asking to leave')
        ->call('confirmReleaseCustomer', $transfer->id)
        ->assertForbidden();
});
