<?php

use App\Enums\AuditAction;
use App\Enums\ItemStatus;
use App\Enums\PlanTier;
use App\Models\AuditEvent;
use App\Models\Item;
use App\Models\Media;
use App\Models\TourProfile;
use App\Models\User;
use App\Services\Catalog\ListingReadiness;
use Illuminate\Support\Facades\Storage;

use function Pest\Laravel\artisan;
use function Pest\Laravel\travelTo;

beforeEach(function () {
    travelTo('2026-12-19 09:00:00');
});

test('the agency\'s app shows the demo tours, hotels and visas, each ready to sell with its photo stored', function () {
    $tenant = tenantOnDomain(tier: PlanTier::Basic);

    artisan('demo:seed-listings', ['agency' => $tenant->id])
        ->expectsOutputToContain('Added 15 demo listing(s)')
        ->assertSuccessful();

    foreach (['tour', 'hotel', 'visa'] as $type) {
        callApi($tenant, 'GET', "listings?type={$type}")->assertOk()->assertJsonCount(5, 'data');
    }

    withinTenant($tenant, function (): void {
        $readiness = app(ListingReadiness::class);

        foreach (Item::query()->with('tourProfile')->get() as $item) {
            expect($readiness->missingFor($item))->toBe([], "{$item->slug} is not ready to sell");
        }

        expect(Media::query()->get()->every(fn (Media $media): bool => Storage::disk(Media::DISK)->exists($media->path)))->toBeTrue();
    });
});

test('a demo tour that has left is moved forward whole weeks with its stops, and one still to come keeps its dates', function () {
    $tenant = tenantOnDomain();

    artisan('demo:seed-listings', ['agency' => $tenant->id])->assertSuccessful();

    $dates = withinTenant($tenant, function (): array {
        $datesOf = fn (string $slug): array => [
            ...TourProfile::query()->whereRelation('item', 'slug', $slug)->sole()->only(['departs_on', 'returns_on']),
            ...Item::query()->where('slug', $slug)->sole()->itineraryStops()->orderBy('sequence')->get()->flatMap(fn ($stop): array => [$stop->starts_on, $stop->ends_on])->all(),
        ];

        return array_map(
            fn (string $slug): array => array_map(fn ($date): string => $date->toDateString(), array_values($datesOf($slug))),
            ['japan-discovery', 'seoul-busan-explorer'],
        );
    });

    // Japan Discovery left on Tuesday, December 1, 2026: 15 weeks later is a Tuesday too.
    expect($dates[0])->toBe(['2027-03-16', '2027-03-27', '2027-03-16', '2027-03-19', '2027-03-20', '2027-03-23', '2027-03-24', '2027-03-27'])
        ->and($dates[1])->toBe(['2027-01-10', '2027-01-17', '2027-01-10', '2027-01-13', '2027-01-14', '2027-01-15', '2027-01-16', '2027-01-17']);
});

test('run again, it adds only what is missing and leaves the agency\'s own version, even a deleted one, alone', function () {
    $tenant = tenantOnDomain();
    withinTenant($tenant, function (): void {
        Item::factory()->create(['slug' => 'hotel-palwa', 'name' => 'Our own Palwa', 'item_status' => ItemStatus::Draft]);
        Item::factory()->create(['slug' => 'japan-evisa'])->delete();
    });

    artisan('demo:seed-listings', ['agency' => $tenant->id])->expectsOutputToContain('Added 13 demo listing(s)')->assertSuccessful();
    artisan('demo:seed-listings', ['agency' => $tenant->id])->expectsOutputToContain('Added 0 demo listing(s)')->assertSuccessful();

    withinTenant($tenant, function (): void {
        expect(Item::withTrashed()->count())->toBe(15)
            ->and(Item::query()->where('slug', 'hotel-palwa')->sole()->only(['name', 'item_status']))->toBe(['name' => 'Our own Palwa', 'item_status' => ItemStatus::Draft])
            ->and(Item::query()->where('slug', 'japan-evisa')->exists())->toBeFalse();
    });
});

test('it touches no other agency, adds no account, and the audit log says where the listings came from', function () {
    $tenant = tenantOnDomain();
    $otherAgency = tenantOnDomain();

    artisan('demo:seed-listings', ['agency' => $tenant->id])->assertSuccessful();

    $events = withinTenant($tenant, fn () => AuditEvent::query()->where('subject_type', 'item')->get());
    expect(withinTenant($otherAgency, fn (): int => Item::query()->count()))->toBe(0)
        ->and(User::query()->count())->toBe(0)
        ->and($events)->toHaveCount(15)
        ->and($events->pluck('action')->unique()->all())->toBe([AuditAction::ItemPublished])
        ->and($events->pluck('actor_id')->unique()->all())->toBe([null])
        ->and($events->firstWhere('description', 'Hotel Palwa Dumaguete added and published as a demo listing.'))->not->toBeNull();
});

test('an agency without a plan gets its listings, with a warning that its app shows none of them yet', function () {
    $tenant = tenantOnDomain();

    artisan('demo:seed-listings', ['agency' => $tenant->id])
        ->expectsOutputToContain('has no plan with the catalog')
        ->assertSuccessful();
});

test('an unknown agency, or one still being set up, is refused', function (string $agencyId, string $message) {
    artisan('demo:seed-listings', ['agency' => $agencyId])->expectsOutputToContain($message)->assertFailed();
})->with([
    'unknown' => [fn (): string => 'nowhere', 'No agency is called [nowhere]'],
    'being set up' => [fn (): string => agencyBeingSetUp()->id, 'is still being set up'],
]);
