<?php

use App\Enums\AuditAction;
use App\Enums\Role;
use App\Models\AuditEvent;
use App\Models\PersonalAccessToken;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;

use function Pest\Laravel\actingAs;

const CHROME_ON_WINDOWS = 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/131.0 Safari/537.36';
const SAFARI_ON_IPHONE = 'Mozilla/5.0 (iPhone; CPU iPhone OS 18_1 like Mac OS X) AppleWebKit/605.1.15 (KHTML, like Gecko) Version/18.1 Mobile/15E148 Safari/604.1';

/**
 * Open the signed-in devices page as the user, from within the agency.
 */
function devicesPage(Tenant $tenant, User $user): Testable
{
    tenancy()->initialize($tenant);

    return Livewire::actingAs($user)->test('pages::tenant.devices');
}

/**
 * A browser session row for the user in the agency's own sessions table.
 */
function browserSession(User $user, string $id, string $userAgent = CHROME_ON_WINDOWS): void
{
    DB::table('sessions')->insert([
        'id' => $id,
        'user_id' => $user->id,
        'ip_address' => '203.0.113.7',
        'user_agent' => $userAgent,
        'payload' => '',
        'last_activity' => now()->getTimestamp(),
    ]);
}

/**
 * @return list<string>
 */
function sessionIds(): array
{
    return DB::table('sessions')->orderBy('id')->pluck('id')->all();
}

test('any of the agency\'s staff opens the page from the agency\'s domain', function () {
    $agency = tenantOnDomain();
    $admin = User::factory()->role(Role::Admin)->for($agency)->create();
    $staff = User::factory()->role(Role::Staff)->for($agency)->create();
    actingAs($staff)->get("http://{$agency->id}.localhost/devices")
        ->assertOk()
        ->assertSee('Signed-in devices');
});

test('the page lists the user\'s own browsers, this one marked', function () {
    $agency = tenantOnDomain();
    $admin = User::factory()->role(Role::Admin)->for($agency)->create();
    $staff = User::factory()->role(Role::Staff)->for($agency)->create();
    $page = devicesPage($agency, $staff);
    browserSession($staff, session()->getId(), CHROME_ON_WINDOWS);
    browserSession($staff, 'staff-phone', SAFARI_ON_IPHONE);
    browserSession($admin, 'admin-laptop', 'Firefox/133.0 (Linux)');

    expect(collect($page->instance()->sessions())->pluck('current', 'device')->all())
        ->toBe(['Chrome on Windows' => true, 'Safari on iPhone' => false]);
});

test('signing out other devices ends the user\'s other browsers only', function () {
    $agency = tenantOnDomain();
    $admin = User::factory()->role(Role::Admin)->for($agency)->create();
    $staff = User::factory()->role(Role::Staff)->for($agency)->create();
    $page = devicesPage($agency, $staff);
    $current = session()->getId();
    browserSession($staff, $current);
    browserSession($staff, 'staff-phone');
    browserSession($admin, 'admin-laptop');

    $page->call('signOutOtherDevices');

    expect(sessionIds())->toEqualCanonicalizing([$current, 'admin-laptop'])
        ->and(AuditEvent::query()->where('action', AuditAction::AuthLogout)->value('context'))
        ->toBe(['scope' => 'other_devices', 'signed_out' => 1]);
});

test('the admin signs everyone at the agency out, staff and customers, but stays signed in', function () {
    $agency = tenantOnDomain();
    $admin = User::factory()->role(Role::Admin)->for($agency)->create();
    $staff = User::factory()->role(Role::Staff)->for($agency)->create();
    $customer = User::factory()->role(Role::Customer)->for($agency)->create(['remember_token' => 'customer-remember']);
    $customer->createToken('Pixel 8', ['agency:'.$agency->id]);
    $staff->forceFill(['remember_token' => 'staff-remember'])->save();
    $page = devicesPage($agency, $admin);
    $current = session()->getId();
    browserSession($admin, $current);
    browserSession($staff, 'staff-laptop');

    $page->call('confirmSignEveryoneOut')
        ->set('reason', 'A shared password leaked.')
        ->call('signEveryoneOut')
        ->assertHasNoErrors();

    expect(sessionIds())->toBe([$current])
        ->and(PersonalAccessToken::query()->where('tokenable_id', $customer->id)->exists())->toBeFalse()
        ->and($staff->refresh()->remember_token)->toBeNull()
        ->and($customer->refresh()->remember_token)->toBeNull()
        ->and(AuditEvent::query()->where('action', AuditAction::AuthLogout)->sole())
        ->description->toBe('A shared password leaked.')
        ->context->toBe(['scope' => 'agency', 'signed_out' => 2]);
});

test('signing everyone out needs a reason', function () {
    $agency = tenantOnDomain();
    $admin = User::factory()->role(Role::Admin)->for($agency)->create();
    $staff = User::factory()->role(Role::Staff)->for($agency)->create();
    devicesPage($agency, $admin)
        ->call('confirmSignEveryoneOut')
        ->call('signEveryoneOut')
        ->assertHasErrors(['reason' => 'required']);
});

test('only the admin may sign everyone out', function () {
    $agency = tenantOnDomain();
    $admin = User::factory()->role(Role::Admin)->for($agency)->create();
    $staff = User::factory()->role(Role::Staff)->for($agency)->create();
    $page = devicesPage($agency, User::factory()->role(Role::Manager)->for($agency)->create())
        ->assertDontSee('Sign everyone out');

    $page->call('signEveryoneOut')->assertForbidden();
});
