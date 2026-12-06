<?php

use App\Enums\ItemType;
use App\Enums\PaymentRecordStatus;
use App\Enums\PlanTier;
use App\Enums\RefundStatus;
use App\Enums\Role;
use App\Enums\TenantStatus;
use App\Models\Booking;
use App\Models\Payment;
use App\Models\Refund;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Booking\BookingDraftLine;
use App\ValueObjects\Money;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;

use function Pest\Laravel\actingAs;
use function Pest\Laravel\get;
use function Pest\Laravel\travelTo;

/**
 * Open the agency's income and usage page as its Admin, from within the agency.
 */
function agencyAnalytics(Tenant $tenant): Testable
{
    $admin = User::factory()->role(Role::Admin)->for($tenant)->create();
    tenancy()->initialize($tenant);

    return Livewire::actingAs($admin)->test('pages::tenant.analytics');
}

test('income and usage are the Admin\'s, on a plan with analytics', function (Role $role, PlanTier $tier, int $status) {
    $tenant = tenantOnDomain(tier: $tier);

    actingAs(User::factory()->role($role)->for($tenant)->create());

    get("http://{$tenant->id}.localhost/analytics")->assertStatus($status);
})->with([
    'the Admin on Pro' => [Role::Admin, PlanTier::Pro, 200],
    'a manager on Pro' => [Role::Manager, PlanTier::Pro, 403],
    'the Admin on Advanced' => [Role::Admin, PlanTier::Advanced, 403],
]);

test('income sums what was paid and refunded into its month, leaving out failed payments and other periods', function () {
    travelTo('2026-11-15 12:00:00');
    $tenant = tenantOnDomain(tier: PlanTier::Pro);

    withinTenant($tenant, function (): void {
        $booking = Booking::factory()->approved()->create(['total' => Money::parse('5000.00', 'PHP')]);
        $card = Payment::factory()->for($booking)->amount(Money::parse('1000.00', 'PHP'))->create(['paid_at' => '2026-11-02 09:00:00']);
        Payment::factory()->for($booking)->amount(Money::parse('500.00', 'PHP'))->create(['paid_at' => '2026-09-20 09:00:00']);
        Payment::factory()->for($booking)->amount(Money::parse('700.00', 'PHP'))->create(['paid_at' => '2026-11-03 09:00:00', 'status' => PaymentRecordStatus::Failed]);
        Payment::factory()->for($booking)->amount(Money::parse('900.00', 'PHP'))->create(['paid_at' => '2025-10-31 09:00:00']);
        Refund::factory()->for($booking)->for($card)->create(['amount' => Money::parse('200.00', 'PHP'), 'status' => RefundStatus::Processed, 'processed_at' => '2026-11-10 09:00:00']);
    });

    $page = agencyAnalytics($tenant);
    $income = $page->instance()->income;

    expect($income['labels'])->toHaveCount(12)
        ->and($income['labels'][0])->toBe('Dec 2025')
        ->and(array_slice($income['received'], -3))->toBe([50000, 0, 100000])
        ->and(array_slice($income['refunded'], -1))->toBe([20000])
        ->and(array_sum($income['received']))->toBe(150000);

    $page->assertSeeInOrder(['Received', '1,500.00', 'Refunded', '200.00', 'Kept', '1,300.00']);

    $byDay = $page->set('period', 'day')->instance()->income;

    expect($byDay['labels'])->toHaveCount(30)
        ->and(array_sum($byDay['received']))->toBe(100000);
});

test('a closed agency\'s income is hidden and never sent to the browser', function () {
    $tenant = tenantOnDomain(TenantStatus::Closed, PlanTier::Pro);

    withinTenant($tenant, fn () => Payment::factory()->for(Booking::factory()->approved()->create())->amount(Money::parse('1234.00', 'PHP'))->create());

    agencyAnalytics($tenant)
        ->assertSeeHtml('data-test="income-hidden"')
        ->assertDontSee('1,234.00')
        ->assertDontSeeHtml('data-test="income-totals"');
});

test('usage shows how full each room and seat is, fullest first, without visas, and filters by kind', function () {
    travelTo('2026-11-03 10:00:00');
    $tenant = tenantOnDomain(tier: PlanTier::Pro);
    $customer = User::factory()->role(Role::Customer)->for($tenant)->create();

    [$room, $seat, $visa] = withinTenant($tenant, function () use ($customer): array {
        $room = bookableRoom(rooms: 2);
        $seat = seatOnTour(stock: 4);
        $visa = bookableVisa();

        bookFor($customer, [new BookingDraftLine($room->id, stay: stay('2026-11-10', '2026-11-12'))]);
        bookFor($customer, [new BookingDraftLine($seat->id)]);
        bookFor($customer, [new BookingDraftLine($visa->id)]);

        return [$room, $seat, $visa];
    });

    $page = agencyAnalytics($tenant);
    $usage = collect($page->instance()->usage);

    expect($usage->map(fn (array $row): array => [$row['option']->id, $row['held'], $row['capacity'], $row['percent']])->all())
        ->toBe([[$seat->id, 1, 4, 25], [$room->id, 2, 60, 3]]);

    $page->assertSeeHtml("data-test=\"usage-{$seat->id}\"")
        ->assertDontSeeHtml("data-test=\"usage-{$visa->id}\"")
        ->set('type', (string) ItemType::Hotel->value)
        ->assertSeeHtml("data-test=\"usage-{$room->id}\"")
        ->assertDontSeeHtml("data-test=\"usage-{$seat->id}\"");
});
