<?php

use App\Enums\AuditAction;
use App\Enums\PlanTier;
use App\Enums\Role;
use App\Models\AuditEvent;
use App\Models\Booking;
use App\Models\Item;
use App\Models\Review;
use App\Models\Tenant;
use App\Models\User;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;

use function Pest\Laravel\actingAs;

/**
 * Open the agency's reviews page as the user, from within the agency.
 */
function agencyReviews(Tenant $tenant, User $user): Testable
{
    tenancy()->initialize($tenant);

    return Livewire::actingAs($user)->test('pages::tenant.reviews');
}

/**
 * A published tour rated by a five-star and a two-star review, its rating
 * counted from both. Call inside the agency.
 *
 * @return array{0: Item, 1: Review}
 */
function tourWithTwoReviews(): array
{
    $item = Item::factory()->published()->create(['name' => 'Hokkaido Winter Tour']);
    Review::factory()->for($item)->create(['rating' => 5]);
    $harsh = Review::factory()->for($item)->create(['rating' => 2, 'title' => 'Never again']);
    $item->recomputeRating();

    return [$item, $harsh];
}

test('staff open the reviews page on the agency\'s domain; customers are refused', function () {
    $tenant = tenantOnDomain(tier: PlanTier::Advanced);

    actingAs(User::factory()->role(Role::Staff)->for($tenant)->create())
        ->get("http://{$tenant->id}.localhost/reviews")
        ->assertOk()
        ->assertSee('Reviews');

    tenancy()->end();

    actingAs(User::factory()->role(Role::Customer)->for($tenant)->create())
        ->get("http://{$tenant->id}.localhost/reviews")
        ->assertForbidden();
});

test('hiding a review takes it out of the listing\'s rating, and is audited', function () {
    $tenant = tenantOnDomain(tier: PlanTier::Advanced);
    $manager = User::factory()->role(Role::Manager)->for($tenant)->create();
    tenancy()->initialize($tenant);
    [$item, $harsh] = tourWithTwoReviews();

    agencyReviews($tenant, $manager)
        ->call('confirmStep', 'hideReview', $harsh->id)
        ->assertSee('Hide this review?')
        ->call('moderate')
        ->assertHasNoErrors();

    expect($harsh->fresh()?->is_approved)->toBeFalse()
        ->and($item->fresh()?->only(['rating_avg', 'reviews_count']))->toBe(['rating_avg' => '5.00', 'reviews_count' => 1])
        ->and(AuditEvent::query()->where('action', AuditAction::ReviewRejected)->sole()->actor_id)->toBe($manager->id);
});

test('showing a hidden review again counts it toward the rating once more', function () {
    $tenant = tenantOnDomain(tier: PlanTier::Advanced);
    tenancy()->initialize($tenant);
    [$item, $harsh] = tourWithTwoReviews();
    $harsh->forceFill(['is_approved' => false])->save();
    $item->recomputeRating();

    agencyReviews($tenant, User::factory()->role(Role::Manager)->for($tenant)->create())
        ->call('confirmStep', 'showReview', $harsh->id)
        ->call('moderate')
        ->assertHasNoErrors();

    expect($item->fresh()?->only(['rating_avg', 'reviews_count']))->toBe(['rating_avg' => '3.50', 'reviews_count' => 2]);
});

test('a featured review is unfeatured, then featured again', function () {
    $tenant = tenantOnDomain(tier: PlanTier::Advanced);
    tenancy()->initialize($tenant);
    $review = Review::factory()->create(['is_featured' => true]);
    $manager = User::factory()->role(Role::Manager)->for($tenant)->create();

    agencyReviews($tenant, $manager)->call('confirmStep', 'unfeatureReview', $review->id)->call('moderate')->assertHasNoErrors();
    $afterUnfeature = $review->fresh()?->is_featured;

    agencyReviews($tenant, $manager)->call('confirmStep', 'featureReview', $review->id)->call('moderate')->assertHasNoErrors();

    expect([$afterUnfeature, $review->fresh()?->is_featured])->toBe([false, true]);
});

test('without Reviews a manager can hide an abusive review, but not feature one', function () {
    $tenant = tenantOnDomain(tier: PlanTier::Basic);
    $manager = User::factory()->role(Role::Manager)->for($tenant)->create();
    tenancy()->initialize($tenant);
    $abusive = Review::factory()->create();
    $other = Review::factory()->create();

    agencyReviews($tenant, $manager)
        ->assertSee('You can still hide reviews and stop featuring them, but not show or feature them.')
        ->call('confirmStep', 'hideReview', $abusive->id)
        ->call('moderate')
        ->assertHasNoErrors();

    agencyReviews($tenant, $manager)
        ->call('confirmStep', 'featureReview', $other->id)
        ->assertForbidden();

    expect([$abusive->fresh()?->is_approved, $other->fresh()?->is_featured])->toBe([false, false]);
});

test('a step the page does not offer is refused', function () {
    $tenant = tenantOnDomain(tier: PlanTier::Advanced);
    tenancy()->initialize($tenant);
    $review = Review::factory()->create();

    agencyReviews($tenant, User::factory()->role(Role::Manager)->for($tenant)->create())
        ->call('confirmStep', 'delete', $review->id)
        ->assertNotFound();

    expect(Review::query()->whereKey($review->id)->exists())->toBeTrue();
});

test('a review already hidden elsewhere is reported, not hidden twice', function () {
    $tenant = tenantOnDomain(tier: PlanTier::Advanced);
    tenancy()->initialize($tenant);
    $review = Review::factory()->create();

    $page = agencyReviews($tenant, User::factory()->role(Role::Manager)->for($tenant)->create())
        ->call('confirmStep', 'hideReview', $review->id);

    $review->forceFill(['is_approved' => false])->save();

    $page->call('moderate')->assertHasErrors(['review' => 'This review is already hidden.']);

    expect(AuditEvent::query()->where('action', AuditAction::ReviewRejected)->count())->toBe(0);
});

test('the list filters to hidden reviews and searches by booking reference', function () {
    $tenant = tenantOnDomain(tier: PlanTier::Advanced);
    tenancy()->initialize($tenant);
    Review::factory()->hidden()->create(['title' => 'Hidden one']);
    Review::factory()->create(['title' => 'Showing one']);
    Review::factory()->for(Booking::factory()->state(['reference' => 'DGTE-2026-0042']))->create(['title' => 'Found by reference']);

    $page = agencyReviews($tenant, User::factory()->role(Role::Manager)->for($tenant)->create());

    $page->set('visibility', 'hidden')->assertSee('Hidden one')->assertDontSee('Showing one');
    $page->set('visibility', '')->set('search', 'DGTE-2026-0042')->assertSee('Found by reference')->assertDontSee('Hidden one');
});

test('what a customer wrote is shown escaped', function () {
    $tenant = tenantOnDomain(tier: PlanTier::Advanced);
    tenancy()->initialize($tenant);
    Review::factory()->create(['content' => '<script>alert(1)</script>']);

    agencyReviews($tenant, User::factory()->role(Role::Manager)->for($tenant)->create())
        ->assertSee('<script>alert(1)</script>')
        ->assertDontSee('<script>alert(1)</script>', escape: false);
});
