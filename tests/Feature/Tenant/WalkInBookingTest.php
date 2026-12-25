<?php

use App\Enums\BookingApprovalStatus;
use App\Enums\BookingQuestionType;
use App\Enums\PlanTier;
use App\Enums\Role;
use App\Models\Booking;
use App\Models\BookingAnswer;
use App\Models\BookingQuestion;
use App\Models\Option;
use App\Models\Tenant;
use App\Models\User;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;

use function Pest\Laravel\actingAs;
use function Pest\Laravel\travelTo;

/**
 * Open the walk-in booking wizard as the user, from within the agency.
 */
function walkInDesk(Tenant $tenant, User $user): Testable
{
    tenancy()->initialize($tenant);

    return Livewire::actingAs($user)->test('pages::tenant.new-booking');
}

test('staff open the walk-in booking on the agency\'s domain', function () {
    $tenant = tenantOnDomain(tier: PlanTier::Basic);

    actingAs(User::factory()->role(Role::Staff)->for($tenant)->create())
        ->get("http://{$tenant->id}.localhost/bookings/new")
        ->assertSee('Who is the guest?');
});

test('without Bookings in its plan the agency cannot book for a walk-in guest', function () {
    $tenant = tenantOnDomain(tier: null);

    actingAs(User::factory()->role(Role::Staff)->for($tenant)->create())
        ->get("http://{$tenant->id}.localhost/bookings/new")
        ->assertForbidden();
});

test('staff register a new guest and book them a room, approved at once, then go on to the booking', function () {
    travelTo('2026-12-01 09:00:00');
    $tenant = tenantOnDomain(tier: PlanTier::Basic);
    $staff = User::factory()->role(Role::Staff)->for($tenant)->create();
    $room = withinTenant($tenant, fn (): Option => bookableRoom(2));

    $desk = walkInDesk($tenant, $staff)
        ->set(['guest_mode' => 'new', 'first_name' => 'Ana', 'last_name' => 'Cruz', 'email' => 'ana.cruz@example.com'])
        ->call('nextStep')
        ->set(['option_id' => $room->id, 'quantity' => '1'])
        ->call('nextStep')
        ->set(['starts_on' => '2026-12-10', 'ends_on' => '2026-12-13', 'adults' => '2'])
        ->call('nextStep')
        ->assertSee('₱597.00')
        ->call('nextStep');

    $booking = Booking::query()->with('lines')->sole();
    $guest = User::query()->where('email', 'ana.cruz@example.com')->sole();
    $desk->assertRedirectToRoute('tenant.bookings.show', ['booking' => $booking->id]);
    expect($booking->only(['customer_id', 'approval_status', 'approved_by']))->toBe(['customer_id' => $guest->id, 'approval_status' => BookingApprovalStatus::Approved, 'approved_by' => $staff->id]);
    expect($booking->lines->sole()->only(['quantity', 'nights', 'adults']))->toBe(['quantity' => 1, 'nights' => 3, 'adults' => 2]);
});

test('an agency\'s customer is booked a tour seat, which departs on the tour\'s own dates', function () {
    $tenant = tenantOnDomain(tier: PlanTier::Basic);
    $customer = User::factory()->role(Role::Customer)->for($tenant)->create(['first_name' => 'Beatriz', 'last_name' => 'Alonzo']);
    $seat = withinTenant($tenant, fn (): Option => seatOnTour());

    walkInDesk($tenant, User::factory()->role(Role::Staff)->for($tenant)->create())
        ->set('customer_search', 'Beatriz')
        ->assertSee($customer->email)
        ->set('customer_id', $customer->id)
        ->call('nextStep')
        ->set(['option_id' => $seat->id, 'quantity' => '2'])
        ->call('nextStep')
        ->assertSee('Departs with the tour')
        ->call('nextStep')
        ->call('nextStep')
        ->assertHasNoErrors();

    expect(Booking::query()->sole()->only(['customer_id', 'approval_status']))->toBe(['customer_id' => $customer->id, 'approval_status' => BookingApprovalStatus::Approved]);
});

test('a booking the stock cannot cover stops at the dates, before the guest is registered or anything booked', function () {
    travelTo('2026-12-01 09:00:00');
    $tenant = tenantOnDomain(tier: PlanTier::Basic);
    $room = withinTenant($tenant, fn (): Option => bookableRoom(1));

    $desk = walkInDesk($tenant, User::factory()->role(Role::Staff)->for($tenant)->create())
        ->set(['guest_mode' => 'new', 'first_name' => 'Ana', 'last_name' => 'Cruz', 'email' => 'ana.cruz@example.com'])
        ->call('nextStep')
        ->set(['option_id' => $room->id, 'quantity' => '2'])
        ->call('nextStep')
        ->set(['starts_on' => '2026-12-10', 'ends_on' => '2026-12-12'])
        ->call('nextStep')
        ->assertSet('step', 3);

    expect($desk->errors()->first('availability'))->toBe('Only 1 of Room 101 left for these dates.');
    expect(User::query()->where('email', 'ana.cruz@example.com')->exists())->toBeFalse();
    expect(Booking::query()->count())->toBe(0);
});

test('more guests than the listing takes stop at the dates, each under its own field', function () {
    travelTo('2026-12-01 09:00:00');
    $tenant = tenantOnDomain(tier: PlanTier::Basic);
    $customer = User::factory()->role(Role::Customer)->for($tenant)->create();
    $seat = withinTenant($tenant, fn (): Option => seatOnTour());

    walkInDesk($tenant, User::factory()->role(Role::Staff)->for($tenant)->create())
        ->set('customer_id', $customer->id)
        ->call('nextStep')
        ->set(['option_id' => $seat->id, 'quantity' => '1'])
        ->call('nextStep')
        ->set(['adults' => '5', 'kids' => '3'])
        ->call('nextStep')
        ->assertSet('step', 3)
        ->assertHasErrors([
            'adults' => 'Solo takes at most 4 adults for the 1 booked.',
            'kids' => 'Solo takes at most 2 children for the 1 booked.',
        ])
        ->set(['adults' => '4', 'kids' => '2'])
        ->call('nextStep')
        ->assertHasNoErrors()
        ->assertSet('step', 4);
});

test('the desk\'s selects start on their placeholders, and every question of the chosen option starts unanswered', function () {
    $tenant = tenantOnDomain(tier: PlanTier::Basic);
    $customer = User::factory()->role(Role::Customer)->for($tenant)->create();
    [$seat, $size] = withinTenant($tenant, function (): array {
        $seat = seatOnTour();

        return [$seat, BookingQuestion::factory()->ofType(BookingQuestionType::Choice)->create(['item_id' => $seat->item_id, 'label' => 'T-shirt size'])];
    });

    // '' matches each select's placeholder option. A null or a missing answer
    // would leave the browser showing the first option as picked while none is.
    walkInDesk($tenant, User::factory()->role(Role::Staff)->for($tenant)->create())
        ->assertSet('customer_id', '', true)
        ->assertSet('option_id', '', true)
        ->set('customer_id', (string) $customer->id)
        ->call('nextStep')
        ->assertSet('step', 2)
        ->set('option_id', (string) $seat->id)
        ->assertSet('answers', [$size->id => ''], true);
});

test('the desk asks the listing\'s questions with the dates: a required one left open stops there, and the answers go on the booking', function () {
    $tenant = tenantOnDomain(tier: PlanTier::Basic);
    $customer = User::factory()->role(Role::Customer)->for($tenant)->create(['first_name' => 'Beatriz']);
    [$seat, $insured, $size] = withinTenant($tenant, function (): array {
        $seat = seatOnTour();

        return [
            $seat,
            BookingQuestion::factory()->ofType(BookingQuestionType::YesNo)->required()->create(['item_id' => $seat->item_id, 'label' => 'Travel insurance?']),
            BookingQuestion::factory()->ofType(BookingQuestionType::Choice)->create(['item_id' => $seat->item_id, 'sequence' => 2, 'label' => 'T-shirt size']),
        ];
    });

    $desk = walkInDesk($tenant, User::factory()->role(Role::Staff)->for($tenant)->create())
        ->set('customer_id', $customer->id)
        ->call('nextStep')
        ->set(['option_id' => $seat->id, 'quantity' => '1'])
        ->call('nextStep')
        ->assertSee(['Travel insurance?', 'T-shirt size'])
        ->call('nextStep')
        ->assertSet('step', 3);

    expect($desk->errors()->get("answers.{$insured->id}"))->toBe(['Answer this question.']);

    $desk->set("answers.{$insured->id}", 'yes')
        ->set("answers.{$size->id}", 'Large')
        ->call('nextStep')
        ->assertSet('step', 4)
        ->assertSeeInOrder(['Travel insurance?', 'Yes', 'T-shirt size', 'Large'])
        ->call('nextStep')
        ->assertHasNoErrors();

    expect(BookingAnswer::query()->orderBy('id')->pluck('value', 'question_label')->all())->toBe(['Travel insurance?' => 'yes', 'T-shirt size' => 'Large']);
});

test('the desk refuses a date before today on the agency\'s own calendar', function () {
    // 1 AM on 3 November in Manila, still the 2nd in UTC.
    travelTo('2026-11-02 17:00:00');
    $tenant = tenantOnDomain(tier: PlanTier::Basic);
    $customer = User::factory()->role(Role::Customer)->for($tenant)->create();
    $room = withinTenant($tenant, fn (): Option => bookableRoom(1));

    walkInDesk($tenant, User::factory()->role(Role::Staff)->for($tenant)->create())
        ->set('customer_id', $customer->id)
        ->call('nextStep')
        ->set(['option_id' => $room->id, 'quantity' => '1'])
        ->call('nextStep')
        ->set(['starts_on' => '2026-11-02', 'ends_on' => '2026-11-04'])
        ->call('nextStep')
        ->assertHasErrors(['starts_on' => 'The booking cannot start in the past.'])
        ->set('starts_on', '2026-11-03')
        ->call('nextStep')
        ->assertHasNoErrors()
        ->assertSet('step', 4);
});
