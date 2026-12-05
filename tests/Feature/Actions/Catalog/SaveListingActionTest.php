<?php

use App\Actions\Catalog\SaveListingAction;
use App\Enums\AuditAction;
use App\Enums\ItemStatus;
use App\Enums\ItemType;
use App\Enums\PlanTier;
use App\Enums\Role;
use App\Models\AuditEvent;
use App\Models\Item;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Validation\ValidationException;

/**
 * Write a listing of the type as a new member of the agency's staff, inside
 * the agency.
 *
 * @param  array<string, mixed>  $input
 */
function writeListing(Tenant $tenant, ItemType $type, array $input, ?User $actor = null): Item
{
    $actor ??= User::factory()->role(Role::Staff)->for($tenant)->create();

    return withinTenant($tenant, fn (): Item => app(SaveListingAction::class)->create($actor, $type, $input));
}

/**
 * The validation messages the call failed with, by field.
 *
 * @return array<string, list<string>>
 */
function listingErrors(Closure $call): array
{
    try {
        $call();
    } catch (ValidationException $invalid) {
        return $invalid->errors();
    }

    return [];
}

$validTour = [
    'name' => 'Hokkaido Winter Tour', 'description' => 'Snow, onsen and crab.',
    'max_adults' => '20', 'max_kids' => '5', 'baggage_allowance_kg' => '23', 'meeting_point' => 'NAIA Terminal 3',
    'inclusions' => "Round-trip flights\n\n  Hotel, 5 nights  \nBreakfast", 'departs_on' => '2026-12-01', 'returns_on' => '2026-12-06',
];

test('a tour is written as a draft with its profile, its lists one entry per line, and is audited', function () use ($validTour) {
    $tenant = tenantOnDomain(tier: PlanTier::Basic);
    $staff = User::factory()->role(Role::Staff)->for($tenant)->create();

    $tour = writeListing($tenant, ItemType::Tour, $validTour, $staff);

    $after = withinTenant($tenant, fn (): array => [
        'item' => $tour->fresh()?->only(['item_type', 'item_status', 'slug', 'created_by']),
        'profile' => $tour->tourProfile()->firstOrFail()->only(['max_adults', 'max_kids', 'meeting_point', 'inclusions']),
        'audited' => AuditEvent::query()->where('action', AuditAction::ItemCreated)->sole()->actor_id,
    ]);

    expect($after)->toBe([
        'item' => ['item_type' => ItemType::Tour, 'item_status' => ItemStatus::Draft, 'slug' => 'hokkaido-winter-tour', 'created_by' => $staff->id],
        'profile' => ['max_adults' => 20, 'max_kids' => 5, 'meeting_point' => 'NAIA Terminal 3', 'inclusions' => ['Round-trip flights', 'Hotel, 5 nights', 'Breakfast']],
        'audited' => $staff->id,
    ]);
});

test('a deleted listing\'s name is free again, and the new listing gets its own slug', function () use ($validTour) {
    $tenant = tenantOnDomain(tier: PlanTier::Basic);
    $first = writeListing($tenant, ItemType::Tour, $validTour);
    withinTenant($tenant, fn () => $first->delete());

    $second = writeListing($tenant, ItemType::Tour, $validTour);

    expect($second->slug)->toBe('hokkaido-winter-tour-2');
});

test('a name another live listing has is refused, whatever its case', function () use ($validTour) {
    $tenant = tenantOnDomain(tier: PlanTier::Basic);
    writeListing($tenant, ItemType::Tour, $validTour);

    $errors = listingErrors(fn () => writeListing($tenant, ItemType::Tour, [...$validTour, 'name' => ' HOKKAIDO winter tour ']));

    expect($errors['name'] ?? null)->toBe(['Another listing is already called that. Give this one a name of its own.'])
        ->and(withinTenant($tenant, fn (): int => Item::query()->count()))->toBe(1);
});

test('a listing being changed keeps its own name', function () use ($validTour) {
    $tenant = tenantOnDomain(tier: PlanTier::Basic);
    $staff = User::factory()->role(Role::Staff)->for($tenant)->create();
    $tour = writeListing($tenant, ItemType::Tour, $validTour, $staff);

    $changed = withinTenant($tenant, fn (): Item => app(SaveListingAction::class)->update($staff, $tour, [...$validTour, 'description' => 'Now with skiing.']));

    expect($changed->only(['name', 'description']))->toBe(['name' => 'Hokkaido Winter Tour', 'description' => 'Now with skiing.']);
});

test('each type is validated by its own rules', function (ItemType $type, array $input, array $expected) {
    $tenant = tenantOnDomain(tier: PlanTier::Basic);

    $errors = listingErrors(fn () => writeListing($tenant, $type, ['name' => 'A listing', ...$input]));

    expect(array_intersect_key($errors, $expected))->toBe($expected)
        ->and(withinTenant($tenant, fn (): int => Item::query()->count()))->toBe(0);
})->with([
    'a tour returning before it departs' => [ItemType::Tour, ['max_adults' => '20', 'max_kids' => '0', 'meeting_point' => 'NAIA', 'departs_on' => '2026-12-06', 'returns_on' => '2026-12-01'], ['returns_on' => ['The tour must return on or after the day it departs.']]],
    'a tour with no meeting point' => [ItemType::Tour, ['max_adults' => '20', 'max_kids' => '0', 'departs_on' => '2026-12-01', 'returns_on' => '2026-12-06'], ['meeting_point' => ['The meeting point field is required.']]],
    'a visa processed longer at the least than at the most' => [ItemType::Visa, ['processing_days_min' => '10', 'processing_days_max' => '5', 'validity_days' => '90'], ['processing_days_max' => ['The longest processing time cannot be shorter than the shortest.']]],
    'a hotel with a check-in time like the legacy\'s' => [ItemType::Hotel, ['max_adults' => '2', 'check_in_time' => '2:00 PM', 'check_out_time' => '12:00'], ['check_in_time' => ['The check in time field must match the format H:i.']]],
]);

test('a visa and a hotel are written with their own profiles', function () {
    $tenant = tenantOnDomain(tier: PlanTier::Basic);

    $visa = writeListing($tenant, ItemType::Visa, ['name' => 'Japan e-Visa', 'processing_days_min' => '5', 'processing_days_max' => '10', 'validity_days' => '90', 'requirements' => "Passport\nPhoto"]);
    $hotel = writeListing($tenant, ItemType::Hotel, ['name' => 'Bayview Hotel', 'max_adults' => '2', 'amenities' => 'Pool', 'check_in_time' => '14:00', 'check_out_time' => '12:00']);

    expect(withinTenant($tenant, fn (): array => [
        $visa->visaProfile()->firstOrFail()->only(['processing_days_min', 'processing_days_max', 'requirements']),
        $hotel->hotelProfile()->firstOrFail()->only(['max_adults', 'amenities']),
        substr((string) $hotel->hotelProfile()->firstOrFail()->check_in_time, 0, 5),
    ]))->toBe([
        ['processing_days_min' => 5, 'processing_days_max' => 10, 'requirements' => ['Passport', 'Photo']],
        ['max_adults' => 2, 'amenities' => ['Pool']],
        '14:00',
    ]);
});

test('a listing a manager is reviewing cannot be changed, even by a manager', function () use ($validTour) {
    $tenant = tenantOnDomain(tier: PlanTier::Basic);
    $manager = User::factory()->role(Role::Manager)->for($tenant)->create();
    $pending = withinTenant($tenant, fn (): Item => Item::factory()->pending()->create(['name' => 'Before']));

    expect(fn () => withinTenant($tenant, fn (): Item => app(SaveListingAction::class)->update($manager, $pending, $validTour)))
        ->toThrow(AuthorizationException::class);

    expect(withinTenant($tenant, fn (): ?string => $pending->fresh()?->name))->toBe('Before');
});
