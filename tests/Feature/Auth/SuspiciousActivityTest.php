<?php

use App\Enums\AuditAction;
use App\Enums\PlanTier;
use App\Enums\Role;
use App\Enums\TenantStatus;
use App\Models\AuditEvent;
use App\Models\Booking;
use App\Models\Payment;
use App\Models\PlatformAuditEvent;
use App\Models\Refund;
use App\Models\User;
use App\ValueObjects\Money;
use Livewire\Livewire;

use function Pest\Laravel\actingAs;
use function Pest\Laravel\post;

/*
 * CP-12: what shows someone trying what they may not lands in the log of
 * the place it happened, for its Admin (the agency) or the super admin (the
 * platform). The audit page's filter is covered in AgencyAuditLogTest.
 */

test('a wrong password on an agency\'s domain is recorded in that agency\'s log, with the address and never the password', function () {
    $tenant = tenantOnDomain();
    $other = tenantOnDomain();
    $staff = User::factory()->role(Role::Staff)->for($tenant)->create();

    post("http://{$tenant->id}.localhost/login", ['email' => $staff->email, 'password' => 'not-the-password'])
        ->assertSessionHasErrors('email');

    $recorded = withinTenant($tenant, fn (): AuditEvent => AuditEvent::query()->sole());

    expect($recorded->only(['action', 'actor_id', 'description', 'context']))->toBe([
        'action' => AuditAction::AuthLoginFailed,
        'actor_id' => null,
        'description' => "Failed sign-in as {$staff->email}.",
        'context' => ['email' => $staff->email],
    ])
        ->and($recorded->ip_address)->not->toBeNull()
        ->and(json_encode($recorded->toArray()))->not->toContain('not-the-password')
        ->and(withinTenant($other, fn (): int => AuditEvent::query()->count()))->toBe(0)
        ->and(PlatformAuditEvent::query()->where('action', AuditAction::AuthLoginFailed)->count())->toBe(0);
});

test('a wrong password on the platform\'s sign-in is recorded in the platform\'s log', function () {
    $superAdmin = User::factory()->superAdmin()->create();

    post(route('admin.login.store'), ['email' => $superAdmin->email, 'password' => 'not-the-password'])
        ->assertSessionHasErrors('email');

    expect(PlatformAuditEvent::query()->sole()->only(['action', 'tenant_id', 'actor_id', 'context']))->toBe([
        'action' => AuditAction::AuthLoginFailed,
        'tenant_id' => null,
        'actor_id' => null,
        'context' => ['email' => $superAdmin->email],
    ]);
});

test('too many tries locks the sign-in, and the lockout is recorded', function () {
    $tenant = tenantOnDomain();
    $email = User::factory()->role(Role::Staff)->for($tenant)->create()->email;

    collect(range(1, 5))->each(fn () => post("http://{$tenant->id}.localhost/login", ['email' => $email, 'password' => 'wrong']));

    post("http://{$tenant->id}.localhost/login", ['email' => $email, 'password' => 'wrong'])->assertTooManyRequests();

    expect(withinTenant($tenant, fn (): array => AuditEvent::query()->orderBy('id')->pluck('action')->all()))
        ->toBe([...array_fill(0, 5, AuditAction::AuthLoginFailed), AuditAction::AuthLockout]);
});

test('staff refused a manager\'s page are recorded as the actor', function () {
    $tenant = tenantOnDomain(tier: PlanTier::Basic);
    $staff = User::factory()->role(Role::Staff)->for($tenant)->create();

    actingAs($staff)->get("http://{$tenant->id}.localhost/refunds")->assertForbidden();

    expect(withinTenant($tenant, fn (): array => AuditEvent::query()->sole()->only(['action', 'actor_id', 'description'])))->toBe([
        'action' => AuditAction::AuthAccessDenied,
        'actor_id' => $staff->id,
        'description' => 'Refused GET /refunds.',
    ]);
});

test('another agency\'s user refused here is recorded by address, without an actor', function () {
    $tenant = tenantOnDomain(tier: PlanTier::Basic);
    $outsider = User::factory()->role(Role::Admin)->for(tenantOnDomain())->create();

    actingAs($outsider)->get("http://{$tenant->id}.localhost/dashboard")->assertForbidden();

    expect(withinTenant($tenant, fn (): array => AuditEvent::query()->sole()->only(['action', 'actor_id', 'context'])))->toBe([
        'action' => AuditAction::AuthAccessDenied,
        'actor_id' => null,
        'context' => ['route' => 'tenant.dashboard', 'user_id' => $outsider->id, 'email' => $outsider->email],
    ]);
});

test('an action refused for who the user is is recorded, from a Livewire request too', function () {
    $tenant = tenantOnDomain(tier: PlanTier::Basic);
    $staff = User::factory()->role(Role::Staff)->for($tenant)->create();
    tenancy()->initialize($tenant);
    $booking = Booking::factory()->approved()->create();

    Livewire::actingAs($staff)->test('pages::tenant.booking', ['booking' => $booking->id])
        ->call('openPayment')
        ->assertOk();

    Livewire::actingAs(User::factory()->role(Role::Customer)->for($tenant)->create())
        ->test('pages::tenant.booking', ['booking' => $booking->id])
        ->assertForbidden();

    expect(AuditEvent::query()->where('action', AuditAction::AuthAccessDenied)->count())->toBe(1);
});

test('a refusal that is the agency\'s state, read-only or not on its plan, is not suspicious', function () {
    $paused = tenantOnDomain(status: TenantStatus::Paused, tier: PlanTier::Basic);
    tenancy()->initialize($paused);

    Livewire::actingAs(User::factory()->role(Role::Manager)->for($paused)->create())
        ->test('pages::tenant.payments')
        ->call('syncWithStripe')
        ->assertForbidden();

    expect(AuditEvent::query()->count())->toBe(0);

    tenancy()->end();
    $noPlan = tenantOnDomain();
    tenancy()->initialize($noPlan);
    $booking = Booking::factory()->approved()->create(['total' => Money::parse('1000.00', 'PHP')]);
    $refund = Refund::factory()->for($booking)->for(Payment::factory()->for($booking)->amount(Money::parse('1000.00', 'PHP')))->create();

    Livewire::actingAs(User::factory()->role(Role::Manager)->for($noPlan)->create())
        ->test('pages::tenant.refunds')
        ->call('confirmApprove', $refund->id)
        ->assertForbidden();

    expect(AuditEvent::query()->count())->toBe(0);
});
