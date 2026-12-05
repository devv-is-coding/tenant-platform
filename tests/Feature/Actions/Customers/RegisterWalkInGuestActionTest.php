<?php

use App\Actions\Customers\RegisterWalkInGuestAction;
use App\Enums\AuditAction;
use App\Enums\PlanTier;
use App\Enums\Role;
use App\Models\AuditEvent;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Validation\ValidationException;

/**
 * Register a walk-in guest as a member of the agency's staff, from within it.
 *
 * @param  array<string, mixed>  $input
 */
function registerWalkIn(Tenant $tenant, array $input): User
{
    $staff = User::factory()->role(Role::Staff)->for($tenant)->create();

    return withinTenant($tenant, fn (): User => app(RegisterWalkInGuestAction::class)->handle($staff, $input));
}

test('a walk-in guest becomes a verified customer of the agency, named from their email, and is audited', function () {
    $tenant = tenantOnDomain(tier: PlanTier::Basic);

    $guest = registerWalkIn($tenant, ['first_name' => 'Ana', 'last_name' => 'Cruz', 'email' => 'ana.cruz@example.com', 'contact_number' => '09171234567']);

    expect($guest->fresh()?->only(['username', 'role', 'tenant_id', 'is_active', 'contact_number']))->toBe([
        'username' => 'anacruz',
        'role' => Role::Customer,
        'tenant_id' => $tenant->id,
        'is_active' => true,
        'contact_number' => '09171234567',
    ]);
    expect($guest->fresh()?->email_verified_at)->not->toBeNull();
    expect(withinTenant($tenant, fn (): ?string => AuditEvent::query()->where('action', AuditAction::UserCreated)->sole()->description))
        ->toBe('Ana Cruz was registered at the desk as a walk-in guest.');
});

test('a username already taken, by a deleted account too, gets a number', function () {
    $tenant = tenantOnDomain(tier: PlanTier::Basic);
    User::factory()->role(Role::Customer)->create(['username' => 'anacruz'])->delete();

    $guest = registerWalkIn($tenant, ['first_name' => 'Ana', 'last_name' => 'Cruz', 'email' => 'ana.cruz@example.com']);

    expect($guest->username)->toBe('anacruz2');
});

test('an email already on the platform is refused, and no account is made', function () {
    $tenant = tenantOnDomain(tier: PlanTier::Basic);
    User::factory()->role(Role::Customer)->for(tenantOnDomain(tier: PlanTier::Basic))->create(['email' => 'ana.cruz@example.com']);

    $attempt = fn (): User => registerWalkIn($tenant, ['first_name' => 'Ana', 'last_name' => 'Cruz', 'email' => 'ana.cruz@example.com']);

    expect($attempt)->toThrow(ValidationException::class, 'This email already has an account. If they are your customer, find them instead; a customer of another agency must move to yours first.');
    expect(User::query()->where('email', 'ana.cruz@example.com')->count())->toBe(1);
});
