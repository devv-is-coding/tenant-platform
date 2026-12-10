<?php

use App\Enums\PlanTier;
use App\Enums\RefundStatus;
use App\Enums\Role;
use App\Models\Booking;
use App\Models\ChatRequest;
use App\Models\CustomerTransfer;
use App\Models\Item;
use App\Models\PlanChangeRequest;
use App\Models\Refund;
use App\Models\RestoreRequest;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Navigation\NavigationMenu;

use function Pest\Laravel\get;

/**
 * Flatten every link href in a menu, so a test can assert on what is reachable
 * without walking the section/group/link nesting itself.
 *
 * @param  list<array<string, mixed>>  $sections
 * @return list<string>
 */
function navigationHrefs(array $sections): array
{
    $hrefs = [];

    foreach ($sections as $section) {
        if ($section['href'] !== null) {
            $hrefs[] = $section['href'];
        }

        foreach ($section['groups'] as $group) {
            foreach ($group['links'] as $link) {
                $hrefs[] = $link['href'];
            }
        }
    }

    return $hrefs;
}

function navigationFor(?User $user, bool $tenantContext = false): array
{
    return app(NavigationMenu::class)->for($user, $tenantContext);
}

test('super admins get every daily destination on the top bar: dashboard, agencies, billing, requests and the audit log', function () {
    $sections = navigationFor(User::factory()->superAdmin()->create());

    expect(collect($sections)->pluck('label')->all())->toBe(['Dashboard', 'Agencies', 'Billing', 'Requests', 'Audit log', 'Settings'])
        ->and($sections[0]['href'])->toBe(route('admin.dashboard'))
        ->and($sections[4]['href'])->toBe(route('admin.audit.index'));
});

test('requests show how many plan and restore requests are waiting, and no count when none are', function () {
    $superAdmin = User::factory()->superAdmin()->create();
    $requestsCount = fn (): ?int => collect(navigationFor($superAdmin))->firstWhere('label', 'Requests')['count'];
    $none = $requestsCount();
    PlanChangeRequest::factory()->create();
    RestoreRequest::factory()->count(2)->create();
    RestoreRequest::factory()->declined()->create();

    expect([$none, $requestsCount()])->toBe([0, 3]);
});

test('agencies stay marked current on an agency\'s own page, which no link points at', function () {
    $tenant = Tenant::factory()->create();
    get(route('admin.tenants.show', $tenant));

    $agencies = collect(navigationFor(User::factory()->superAdmin()->create()))->firstWhere('label', 'Agencies');

    expect($agencies['current'])->toBeTrue();
});

test('super admins get the dashboard, audit log, agency directory, onboarding, restore and plan requests, plans and overdue invoices, not the customer dashboard', function () {
    $sections = navigationFor(User::factory()->superAdmin()->create());

    expect(navigationHrefs($sections))
        ->toContain(route('admin.dashboard'))
        ->toContain(route('admin.audit.index'))
        ->toContain(route('admin.tenants.index'))
        ->toContain(route('admin.tenants.create'))
        ->toContain(route('admin.restore-requests.index'))
        ->toContain(route('admin.plan-requests.index'))
        ->toContain(route('admin.plans.index'))
        ->toContain(route('admin.invoices.overdue'));
});

test('every other central role never gets the console', function (Role $role) {
    $sections = navigationFor(User::factory()->role($role)->create());

    expect(navigationHrefs($sections))
        ->not->toContain(route('admin.dashboard'))
        ->not->toContain(route('admin.audit.index'))
        ->not->toContain(route('admin.tenants.index'))
        ->not->toContain(route('admin.tenants.create'))
        ->not->toContain(route('admin.restore-requests.index'))
        ->not->toContain(route('admin.plan-requests.index'))
        ->not->toContain(route('admin.plans.index'))
        ->not->toContain(route('admin.invoices.overdue'));
})->with([
    'customer' => Role::Customer,
    'admin' => Role::Admin,
    'manager' => Role::Manager,
    'staff' => Role::Staff,
]);

test('central users get the account settings links', function () {
    $sections = navigationFor(User::factory()->role(Role::Customer)->create());

    expect(navigationHrefs($sections))
        ->toContain(route('profile.edit'))
        ->toContain(route('security.edit'))
        ->toContain(route('appearance.edit'));
});

/*
 * route() does not throw across hosts - the central routes carry a literal
 * domain, so route('profile.edit') on a tenant domain returns a central URL
 * instead of failing. These two assertions are the only thing standing between
 * that and a silent cross-domain link in the tenant navigation.
 */
test('tenant context exposes only the tenant dashboard', function () {
    $sections = navigationFor(User::factory()->role(Role::Staff)->create(), tenantContext: true);

    expect($sections)->toHaveCount(1)
        ->and($sections[0]['href'])->toBe(route('tenant.dashboard'));
});

test('inside an agency, its admin also gets the team, settings, branding, billing, audit log and restore requests; managers and staff do not', function (Role $role, bool $managesAgency) {
    $tenant = tenantOnDomain();
    tenancy()->initialize($tenant);

    $hrefs = navigationHrefs(navigationFor(User::factory()->role($role)->for($tenant)->create(), tenantContext: true));

    expect(in_array(route('tenant.team'), $hrefs, true))->toBe($managesAgency)
        ->and(in_array(route('tenant.settings'), $hrefs, true))->toBe($managesAgency)
        ->and(in_array(route('tenant.branding'), $hrefs, true))->toBe($managesAgency)
        ->and(in_array(route('tenant.audit'), $hrefs, true))->toBe($managesAgency)
        ->and(in_array(route('tenant.billing'), $hrefs, true))->toBe($managesAgency)
        ->and(in_array(route('tenant.restore-requests'), $hrefs, true))->toBe($managesAgency)
        ->and($hrefs)->toContain(route('tenant.dashboard'));
})->with([
    'admin' => [Role::Admin, true],
    'manager' => [Role::Manager, false],
    'staff' => [Role::Staff, false],
]);

test('inside an agency, its managers and admin get the approvals, with how many decisions wait on them; staff do not', function (Role $role, bool $decides) {
    $tenant = tenantOnDomain();
    tenancy()->initialize($tenant);
    Item::factory()->pending()->count(2)->create();
    Item::factory()->approved()->create();
    Refund::factory()->create();
    Refund::factory()->create(['status' => RefundStatus::Approved]);
    CustomerTransfer::factory()->create(['from_tenant_id' => $tenant->id, 'to_tenant_id' => tenantOnDomain()->id]);
    CustomerTransfer::factory()->declined()->create(['from_tenant_id' => $tenant->id, 'to_tenant_id' => tenantOnDomain()->id]);
    tenancy()->initialize($tenant);

    $approvals = collect(navigationFor(User::factory()->role($role)->for($tenant)->create(), tenantContext: true))->firstWhere('label', 'Approvals');

    expect($approvals === null ? null : [navigationHrefs([$approvals]), $approvals['count']])
        ->toBe($decides ? [[route('tenant.listing-approvals'), route('tenant.refunds'), route('tenant.customer-transfers')], 4] : null);
})->with([
    'admin' => [Role::Admin, true],
    'manager' => [Role::Manager, true],
    'staff' => [Role::Staff, false],
]);

test('inside an agency, its managers and admin get the payments under Money, and the admin on a plan with analytics its income and usage; staff get neither', function (Role $role, ?PlanTier $tier, ?array $routes) {
    $tenant = tenantOnDomain(tier: $tier);
    tenancy()->initialize($tenant);

    $money = collect(navigationFor(User::factory()->role($role)->for($tenant)->create(), tenantContext: true))->firstWhere('label', 'Money');

    expect($money === null ? null : navigationHrefs([$money]))->toBe($routes === null ? null : array_map(route(...), $routes));
})->with([
    'admin on Pro' => [Role::Admin, PlanTier::Pro, ['tenant.payments', 'tenant.analytics']],
    'admin with no plan' => [Role::Admin, null, ['tenant.payments']],
    'manager on Pro' => [Role::Manager, PlanTier::Pro, ['tenant.payments']],
    'staff on Pro' => [Role::Staff, PlanTier::Pro, null],
]);

test('inside an agency, all staff get the bookings; managers and the admin also see how many wait for a decision', function (Role $role, ?int $count) {
    $tenant = tenantOnDomain();
    tenancy()->initialize($tenant);
    Booking::factory()->count(2)->create();
    Booking::factory()->approved()->create();

    $bookings = collect(navigationFor(User::factory()->role($role)->for($tenant)->create(), tenantContext: true))->firstWhere('label', 'Bookings');

    expect([$bookings['href'], $bookings['count']])->toBe([route('tenant.bookings'), $count]);
})->with([
    'admin' => [Role::Admin, 2],
    'manager' => [Role::Manager, 2],
    'staff' => [Role::Staff, null],
]);

test('inside an agency, all staff get the catalog on the top bar', function (Role $role) {
    $tenant = tenantOnDomain();
    tenancy()->initialize($tenant);

    $catalog = collect(navigationFor(User::factory()->role($role)->for($tenant)->create(), tenantContext: true))->firstWhere('label', 'Catalog');

    expect($catalog['href'] ?? null)->toBe(route('tenant.catalog'));
})->with([
    'admin' => Role::Admin,
    'manager' => Role::Manager,
    'staff' => Role::Staff,
]);

test('inside an agency, all staff get the reviews on the top bar, with no count', function (Role $role) {
    $tenant = tenantOnDomain();
    tenancy()->initialize($tenant);

    $reviews = collect(navigationFor(User::factory()->role($role)->for($tenant)->create(), tenantContext: true))->firstWhere('label', 'Reviews');

    expect([$reviews['href'] ?? null, $reviews['count'] ?? null])->toBe([route('tenant.reviews'), null]);
})->with([
    'admin' => Role::Admin,
    'manager' => Role::Manager,
    'staff' => Role::Staff,
]);

test('inside an agency with QR check-in, staff get the scanner and the stop codes; without it, neither', function (?PlanTier $tier, bool $shown) {
    $tenant = tenantOnDomain(tier: $tier);
    tenancy()->initialize($tenant);

    $checkIn = collect(navigationFor(User::factory()->role(Role::Staff)->for($tenant)->create(), tenantContext: true))->firstWhere('label', 'Check-in');

    expect($checkIn === null ? null : navigationHrefs([$checkIn]))
        ->toBe($shown ? [route('tenant.check-in'), route('tenant.check-in.stops')] : null);
})->with([
    'on Basic' => [PlanTier::Basic, true],
    'with no plan' => [null, false],
]);

test('tenant context never exposes a central link', function (Role $role) {
    $sections = navigationFor(User::factory()->role($role)->create(), tenantContext: true);

    expect(navigationHrefs($sections))
        ->not->toContain(route('profile.edit'))
        ->not->toContain(route('security.edit'))
        ->not->toContain(route('appearance.edit'))
        ->not->toContain(route('admin.dashboard'))
        ->not->toContain(route('home'));
})->with([
    'admin' => Role::Admin,
    'manager' => Role::Manager,
    'staff' => Role::Staff,
    'super admin' => Role::SuperAdmin,
]);

test('guests get no authenticated links', function () {
    $sections = navigationFor(null);

    expect(navigationHrefs($sections))
        ->toContain(route('home'))
        ->not->toContain(route('admin.dashboard'))
        ->not->toContain(route('profile.edit'));
});

test('a section is marked current when its own route is active', function () {
    get(route('admin.dashboard'));

    $sections = navigationFor(User::factory()->superAdmin()->create());

    expect($sections[0]['current'])->toBeTrue();
});

test('a dropdown is marked current when one of its links is active', function () {
    get(route('profile.edit'));

    $sections = navigationFor(User::factory()->role(Role::Customer)->create());
    $settings = collect($sections)->firstWhere('label', __('Settings'));

    expect($settings['current'])->toBeTrue()
        ->and(collect($settings['groups'][0]['links'])->firstWhere('label', __('Profile'))['current'])->toBeTrue()
        ->and(collect($settings['groups'][0]['links'])->firstWhere('label', __('Security'))['current'])->toBeFalse();
});

test('inside an agency, all staff get the chats, with how many customers wait when the plan has chat', function (?PlanTier $tier, ?int $count) {
    $tenant = tenantOnDomain(tier: $tier);
    tenancy()->initialize($tenant);
    ChatRequest::factory()->count(2)->create();
    ChatRequest::factory()->closed()->create();

    $chats = collect(navigationFor(User::factory()->role(Role::Staff)->for($tenant)->create(), tenantContext: true))->firstWhere('label', 'Chats');

    expect([$chats['href'], $chats['count']])->toBe([route('tenant.chats'), $count]);
})->with([
    'advanced' => [PlanTier::Advanced, 2],
    'basic' => [PlanTier::Basic, null],
]);
