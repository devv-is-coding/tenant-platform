<?php

use App\Enums\PlanTier;
use App\Enums\Role;
use App\Enums\TenantStatus;
use App\Models\Review;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Auth\Access\Response;
use Illuminate\Support\Facades\Gate;

/**
 * Ask the review policy as the user, from within the agency, about a new
 * review (or the Review class for viewAny).
 */
function reviewPolicyAnswer(Tenant $tenant, User $user, string $ability): Response
{
    return withinTenant($tenant, fn (): Response => Gate::forUser($user)->inspect(
        $ability,
        $ability === 'viewAny' ? Review::class : Review::factory()->create(),
    ));
}

test('all the agency\'s staff see and moderate its reviews; customers and outsiders do not', function (Closure $makeUser, bool $moderates) {
    $tenant = tenantOnDomain(tier: PlanTier::Advanced);
    $user = $makeUser($tenant);

    expect(collect(['viewAny', 'showReview', 'hideReview', 'featureReview', 'unfeatureReview'])
        ->mapWithKeys(fn (string $ability): array => [$ability => reviewPolicyAnswer($tenant, $user, $ability)->allowed()])
        ->all())->toBe(['viewAny' => $moderates, 'showReview' => $moderates, 'hideReview' => $moderates, 'featureReview' => $moderates, 'unfeatureReview' => $moderates]);
})->with([
    'its admin' => [fn (Tenant $tenant) => User::factory()->role(Role::Admin)->for($tenant)->create(), true],
    'its manager' => [fn (Tenant $tenant) => User::factory()->role(Role::Manager)->for($tenant)->create(), true],
    'its staff' => [fn (Tenant $tenant) => User::factory()->role(Role::Staff)->for($tenant)->create(), true],
    'its customer' => [fn (Tenant $tenant) => User::factory()->role(Role::Customer)->for($tenant)->create(), false],
    'another agency\'s manager' => [fn () => User::factory()->role(Role::Manager)->for(tenantOnDomain(tier: PlanTier::Advanced))->create(), false],
    'a super admin' => [fn () => User::factory()->superAdmin()->create(), false],
]);

test('without Reviews a manager can still take a review down, but not show or feature one', function () {
    $tenant = tenantOnDomain(tier: PlanTier::Basic);
    $manager = User::factory()->role(Role::Manager)->for($tenant)->create();

    $feature = reviewPolicyAnswer($tenant, $manager, 'featureReview');

    expect($feature->allowed())->toBeFalse()
        ->and($feature->message())->toBe('Reviews & wishlist is available on Advanced.')
        ->and(reviewPolicyAnswer($tenant, $manager, 'showReview')->allowed())->toBeFalse()
        ->and(reviewPolicyAnswer($tenant, $manager, 'hideReview')->allowed())->toBeTrue()
        ->and(reviewPolicyAnswer($tenant, $manager, 'unfeatureReview')->allowed())->toBeTrue();
});

test('a read-only agency\'s manager sees its reviews but cannot moderate them', function () {
    $tenant = tenantOnDomain(TenantStatus::Suspended, PlanTier::Advanced);
    $manager = User::factory()->role(Role::Manager)->for($tenant)->create();

    expect(reviewPolicyAnswer($tenant, $manager, 'viewAny')->allowed())->toBeTrue()
        ->and(reviewPolicyAnswer($tenant, $manager, 'hideReview')->message())->toBe('This agency is suspended, so its records are read-only.');
});
