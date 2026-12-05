<?php

use App\Enums\ItemStatus;
use App\Enums\PlanTier;
use App\Enums\Role;
use App\Models\Item;
use App\Models\Subscription;
use App\Models\User;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;

use function Pest\Laravel\actingAs;

/**
 * Fetch the markup of the first dropdown in the navigation.
 */
function firstNavDropdown(string $html): string
{
    preg_match('/<ui-dropdown.*?<\/ui-dropdown>/s', $html, $matches);

    return $matches[0] ?? '';
}

/*
 * ui-dropdown finds its parts by position rather than by attribute: the trigger
 * is the first button in the subtree and the panel must be the last element
 * child carrying [popover]. Breaking either only logs a console warning, and
 * the menu silently stops opening, so the structure is asserted here.
 */
test('a navigation dropdown keeps the structure ui-dropdown requires', function () {
    $html = actingAs(User::factory()->superAdmin()->create())
        ->get(route('admin.dashboard'))
        ->assertOk()
        ->getContent();

    $dropdown = firstNavDropdown($html);

    expect($dropdown)->not->toBe('')
        ->and($dropdown)->toMatch('/<ui-dropdown[^>]*>\s*<button/')
        ->and($dropdown)->toMatch('/<\/ui-menu>\s*<\/ui-dropdown>$/')
        ->and($dropdown)->toContain('popover=');
});

test('panel rows render a description beneath the label', function () {
    actingAs(User::factory()->superAdmin()->create())
        ->get(route('admin.dashboard'))
        ->assertOk()
        ->assertSee(__('Onboard an agency'))
        ->assertSee(__('Create an agency and its first admin.'));
});

test('the active page is marked for assistive technology, not only visually', function () {
    actingAs(User::factory()->role(Role::Customer)->create())
        ->get(route('profile.edit'))
        ->assertOk()
        ->assertSee('aria-current="page"', escape: false);
});

/*
 * The sidebar survives only as the below-lg drawer, so its absence cannot be
 * asserted directly. These three markers belong to the new shell instead: the
 * horizontal row, its skip link, and the target that link points at.
 */
test('pages render on the navbar shell', function () {
    actingAs(User::factory()->role(Role::Customer)->create())
        ->get(route('dashboard'))
        ->assertOk()
        ->assertSee('data-flux-navbar', escape: false)
        ->assertSee('id="main-content"', escape: false)
        ->assertSee(__('Skip to content'));
});

test('a staff page builds its menu once, for the bar and the mobile drawer alike', function () {
    $tenant = tenantOnDomain(tier: PlanTier::Basic);
    $admin = User::factory()->role(Role::Admin)->for($tenant)->create();
    $refundCounts = 0;
    DB::listen(function (QueryExecuted $query) use (&$refundCounts): void {
        $refundCounts += (int) str_contains($query->sql, 'count(*) as "aggregate" from "refunds"');
    });

    $html = actingAs($admin)->get("http://{$tenant->id}.localhost/dashboard")->assertOk()->getContent();

    expect($refundCounts)->toBe(1)
        ->and(substr_count($html, route('tenant.refunds')))->toBe(2);
});

test('a staff page\'s menu is drawn once per page, then served from the cache', function () {
    $tenant = tenantOnDomain(tier: PlanTier::Basic);
    $admin = User::factory()->role(Role::Admin)->for($tenant)->create();
    $drawn = 0;
    Event::listen('composing: partials.navigation-bar', function () use (&$drawn): void {
        $drawn++;
    });

    foreach (['dashboard', 'bookings', 'dashboard', 'bookings'] as $page) {
        actingAs($admin)->get("http://{$tenant->id}.localhost/{$page}")->assertOk()->assertSee(route('tenant.team'));
    }

    expect($drawn)->toBe(2);
});

test('a cached menu shows a new decision waiting at once', function () {
    $tenant = tenantOnDomain(tier: PlanTier::Basic);
    $admin = User::factory()->role(Role::Admin)->for($tenant)->create();
    $dashboard = "http://{$tenant->id}.localhost/dashboard";
    $waitingOne = '/data-nav-count[^>]*>\s*1<span class="sr-only"> '.__('waiting').'/';

    expect(actingAs($admin)->get($dashboard)->getContent())->not->toMatch($waitingOne);

    withinTenant($tenant, fn (): Item => Item::factory()->create(['item_status' => ItemStatus::Pending]));

    expect(actingAs($admin)->get($dashboard)->getContent())->toMatch($waitingOne);
});

test('a cached menu follows the agency\'s plan at once', function () {
    $tenant = tenantOnDomain();
    $staff = User::factory()->role(Role::Staff)->for($tenant)->create();
    $dashboard = "http://{$tenant->id}.localhost/dashboard";

    actingAs($staff)->get($dashboard)->assertOk()->assertDontSee(route('tenant.check-in'));

    Subscription::factory()->for($tenant)->create(['tier' => PlanTier::Basic]);
    // A new request finds the agency afresh; one test's requests share the app.
    tenancy()->end();

    actingAs($staff)->get($dashboard)->assertOk()->assertSee(route('tenant.check-in'));
});
