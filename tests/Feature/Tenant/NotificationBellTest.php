<?php

use App\Enums\PlanTier;
use App\Enums\Role;
use App\Enums\TenantStatus;
use App\Models\Notification;
use App\Models\PlatformNotice;
use App\Models\Tenant;
use App\Models\User;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;

use function Pest\Laravel\actingAs;

/**
 * Open the bell as the user, from within the agency.
 */
function bellFor(Tenant $tenant, User $user): Testable
{
    tenancy()->initialize($tenant);

    return Livewire::actingAs($user)->test('notification-bell');
}

test('staff see only their own notifications from their own agency', function () {
    $tenant = tenantOnDomain(tier: PlanTier::Basic);
    $other = tenantOnDomain(tier: PlanTier::Basic);
    $manager = User::factory()->role(Role::Manager)->for($tenant)->create();
    withinTenant($tenant, function () use ($manager, $tenant): void {
        Notification::factory()->create(['user_id' => $manager->id, 'message' => 'Maria booked DGTE-2026-0007.']);
        Notification::factory()->create(['user_id' => User::factory()->role(Role::Manager)->for($tenant)->create()->id, 'message' => 'For a colleague.']);
    });
    withinTenant($other, fn (): Notification => Notification::factory()->create(['user_id' => $manager->id, 'message' => 'From another agency.']));

    bellFor($tenant, $manager)
        ->assertSee('Maria booked DGTE-2026-0007.')
        ->assertDontSee('For a colleague.')
        ->assertDontSee('From another agency.')
        ->assertSet('unreadCount', 1);
});

test('the agency\'s admin also hears the platform\'s notices to it, its managers do not', function (Role $role, bool $hears) {
    $tenant = tenantOnDomain(tier: PlanTier::Basic);
    PlatformNotice::factory()->create(['tenant_id' => $tenant->id, 'message' => 'Your plan change was approved.']);
    PlatformNotice::factory()->create(['tenant_id' => tenantOnDomain()->id, 'message' => 'Another agency\'s notice.']);

    $bell = bellFor($tenant, User::factory()->role($role)->for($tenant)->create())->assertDontSee('Another agency\'s notice.');

    $hears ? $bell->assertSee('Your plan change was approved.') : $bell->assertDontSee('Your plan change was approved.');
})->with([
    'its admin' => [Role::Admin, true],
    'its manager' => [Role::Manager, false],
]);

test('without Notifications the booking feed is hidden, but platform notices still reach the admin', function () {
    $tenant = tenantOnDomain(tier: null);
    $admin = User::factory()->role(Role::Admin)->for($tenant)->create();
    withinTenant($tenant, fn (): Notification => Notification::factory()->create(['user_id' => $admin->id, 'message' => 'Maria booked DGTE-2026-0007.']));
    PlatformNotice::factory()->create(['tenant_id' => $tenant->id, 'message' => 'Your subscription is past due.']);

    bellFor($tenant, $admin)
        ->assertDontSee('Maria booked DGTE-2026-0007.')
        ->assertSee('Your subscription is past due.')
        ->assertSee('Booking notifications are available on Basic.')
        ->assertSet('unreadCount', 1);
});

test('a closed agency\'s bell hides the booking feed, which names customers and amounts', function () {
    $tenant = tenantOnDomain(TenantStatus::Closed, PlanTier::Basic);
    $admin = User::factory()->role(Role::Admin)->for($tenant)->create();
    withinTenant($tenant, fn (): Notification => Notification::factory()->create(['user_id' => $admin->id, 'message' => 'Maria booked DGTE-2026-0007 for ₱499.00.']));

    bellFor($tenant, $admin)
        ->assertDontSee('Maria booked DGTE-2026-0007 for ₱499.00.')
        ->assertSee('Booking notifications are hidden while the agency is closed.');
});

test('marking read touches only the user\'s own entries, and mark all reads both feeds', function () {
    $tenant = tenantOnDomain(tier: PlanTier::Basic);
    $admin = User::factory()->role(Role::Admin)->for($tenant)->create();
    [$own, $colleagues] = withinTenant($tenant, fn (): array => [
        Notification::factory()->create(['user_id' => $admin->id]),
        Notification::factory()->create(['user_id' => User::factory()->role(Role::Manager)->for($tenant)->create()->id]),
    ]);
    $notice = PlatformNotice::factory()->create(['tenant_id' => $tenant->id]);

    bellFor($tenant, $admin)
        ->call('markRead', 'feed', $colleagues->id)
        ->assertSet('unreadCount', 2)
        ->call('markAllRead')
        ->assertSet('unreadCount', 0);

    expect(withinTenant($tenant, fn (): array => [$own->fresh()?->is_read, $colleagues->fresh()?->is_read]))->toBe([true, false])
        ->and($notice->fresh()?->only(['read_by']))->toBe(['read_by' => $admin->id]);
});

test('the bell is in the agency\'s header for its staff', function () {
    $tenant = tenantOnDomain(tier: PlanTier::Basic);

    actingAs(User::factory()->role(Role::Staff)->for($tenant)->create())
        ->get("http://{$tenant->id}.localhost/dashboard")
        ->assertOk()
        ->assertSee('data-test="notification-bell"', escape: false);
});
