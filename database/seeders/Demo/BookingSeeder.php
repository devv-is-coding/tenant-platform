<?php

namespace Database\Seeders\Demo;

use App\Enums\ItemType;
use App\Enums\PaymentMethod;
use App\Enums\PlanFeature;
use App\Enums\Role;
use App\Models\Booking;
use App\Models\Item;
use App\Models\Option;
use App\Models\Settings;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Booking\BookingDraft;
use App\Services\Booking\BookingDraftLine;
use App\Services\Booking\BookingService;
use App\Services\Fulfilment\FulfilmentService;
use App\Services\Payment\PaymentService;
use App\Services\Payment\RefundService;
use App\Services\Review\ReviewService;
use App\Services\Wishlist\WishlistService;
use App\ValueObjects\DateRange;
use App\ValueObjects\Money;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * Gives each agency fifteen bookings, one per customer, in every state a
 * booking can be in, with their payments, refunds and check-ins; and, where
 * the plan has them, reviews and wishlists. Every payment is cash or a bank
 * transfer recorded by staff: nothing reaches Stripe, and no money moves.
 *
 * Each is made as of its own day by the services the app uses, so its hold,
 * its stock and its history are what real use would have left.
 *
 * @phpstan-type Scenario array{type: ItemType, listing: int, booked: int, outcome: string, starts?: int, nights?: int, seats?: int, review?: int}
 */
class BookingSeeder extends DemoAgencySeeder
{
    public function __construct(
        private BookingService $bookings,
        private PaymentService $payments,
        private RefundService $refunds,
        private FulfilmentService $fulfilment,
        private ReviewService $reviews,
        private WishlistService $wishlists,
    ) {}

    public function run(): void
    {
        $this->inEachDemoAgency(function (Tenant $tenant, array $agency): void {
            // All of an agency's bookings are made together or not at all, so
            // one booking is enough to tell they are there.
            if (Booking::withTrashed()->exists()) {
                return;
            }

            DB::transaction(function () use ($tenant, $agency): void {
                $customers = $this->team($tenant, Role::Customer);

                foreach ($this->scenarios() as $index => $scenario) {
                    $this->play($tenant, $scenario, $customers[$index], $agency['reviews']);
                }

                if ($tenant->hasFeature(PlanFeature::Reviews)) {
                    $this->fillWishlists(array_slice($customers, 0, 6));
                }
            });
        });
    }

    /**
     * Get the fifteen bookings: the listing by its place in the agency's
     * catalog, and its days counted from today.
     *
     * @return list<Scenario>
     */
    private function scenarios(): array
    {
        return [
            ['type' => ItemType::Hotel, 'listing' => 0, 'booked' => -58, 'starts' => -48, 'nights' => 2, 'outcome' => 'completed', 'review' => 0],
            ['type' => ItemType::Hotel, 'listing' => 1, 'booked' => -44, 'starts' => -35, 'nights' => 3, 'outcome' => 'completed', 'review' => 1],
            ['type' => ItemType::Visa, 'listing' => 0, 'booked' => -50, 'outcome' => 'completed', 'review' => 2],
            ['type' => ItemType::Visa, 'listing' => 1, 'booked' => -36, 'outcome' => 'completed', 'review' => 3],
            ['type' => ItemType::Hotel, 'listing' => 2, 'booked' => -30, 'starts' => -20, 'nights' => 1, 'outcome' => 'no-show'],
            ['type' => ItemType::Hotel, 'listing' => 3, 'booked' => -12, 'starts' => -1, 'nights' => 3, 'outcome' => 'staying'],
            ['type' => ItemType::Visa, 'listing' => 2, 'booked' => -9, 'outcome' => 'paid'],
            ['type' => ItemType::Tour, 'listing' => 0, 'booked' => -6, 'seats' => 2, 'outcome' => 'deposit paid'],
            ['type' => ItemType::Tour, 'listing' => 1, 'booked' => -8, 'seats' => 3, 'outcome' => 'paid'],
            ['type' => ItemType::Tour, 'listing' => 3, 'booked' => -2, 'seats' => 2, 'outcome' => 'awaiting approval'],
            ['type' => ItemType::Hotel, 'listing' => 5, 'booked' => 0, 'starts' => 12, 'nights' => 2, 'outcome' => 'just booked'],
            ['type' => ItemType::Hotel, 'listing' => 6, 'booked' => -15, 'starts' => 9, 'nights' => 2, 'outcome' => 'cancelled'],
            ['type' => ItemType::Tour, 'listing' => 4, 'booked' => -10, 'seats' => 4, 'outcome' => 'rejected'],
            ['type' => ItemType::Hotel, 'listing' => 7, 'booked' => -28, 'starts' => 20, 'nights' => 2, 'outcome' => 'refunded'],
            ['type' => ItemType::Visa, 'listing' => 3, 'booked' => -5, 'outcome' => 'refund requested'],
        ];
    }

    /**
     * Make the booking, then take it as far as its outcome.
     *
     * @param  Scenario  $scenario
     * @param  list<array{rating: int, title: string, content: string}>  $reviews
     */
    private function play(Tenant $tenant, array $scenario, User $customer, array $reviews): void
    {
        $staff = $this->team($tenant, Role::Staff)[0];
        $manager = $this->team($tenant, Role::Manager)[0];
        $bookedOn = $scenario['booked'];
        $bookedAt = $bookedOn === 0 ? CarbonImmutable::now()->subHour() : $this->daysFromToday($bookedOn, 9);
        $option = $this->optionOf($scenario);

        $booking = $this->as($customer, $bookedAt, fn (): Booking => $this->bookings->create(new BookingDraft($customer, [
            new BookingDraftLine(
                optionId: $option->id,
                quantity: $scenario['seats'] ?? 1,
                stay: isset($scenario['starts'], $scenario['nights'])
                    ? DateRange::of($this->day($scenario['starts']), $this->day($scenario['starts'] + $scenario['nights']))
                    : null,
                adults: $scenario['seats'] ?? ($scenario['type'] === ItemType::Hotel ? 2 : 1),
            ),
        ])));

        $outcome = $scenario['outcome'];
        $settle = function (CarbonImmutable $at) use ($booking, $staff): void {
            $this->pay($booking, $staff, $at, Booking::query()->findOrFail($booking->id)->balance(), PaymentMethod::Cash);
        };

        if ($outcome === 'just booked') {
            return;
        }

        if ($outcome === 'rejected') {
            $this->as($manager, $bookedAt->addHours(6), fn (): Booking => $this->bookings->reject($booking, $manager, 'That departure is already full for a group of this size. The next one has room.'));

            return;
        }

        if ($outcome !== 'cancelled') {
            $deposit = $booking->total->percentage(Settings::current()->deposit_percentage);
            $this->pay($booking, $staff, $bookedAt->addHours(3), $deposit, PaymentMethod::BankTransfer);
        }

        if ($outcome === 'awaiting approval') {
            return;
        }

        $this->as($manager, $bookedAt->addHours(6), fn (): Booking => $this->bookings->approve($booking, $manager));

        $startsOn = $scenario['starts'] ?? 0;

        switch ($outcome) {
            case 'cancelled':
                $this->as($customer, $bookedAt->addDays(2), fn (): Booking => $this->bookings->cancel($booking, 'Change of plans.'));
                break;
            case 'paid':
                $settle($bookedAt->addDay());
                break;
            case 'no-show':
                $this->as($staff, $this->daysFromToday($startsOn, 21), fn (): Booking => $this->fulfilment->markNoShow($booking));
                break;
            case 'staying':
                $this->checkIn($booking, $staff, $startsOn, $settle);
                break;
            case 'completed':
                $this->complete($tenant, $scenario, $booking, $staff, $customer, $settle, $reviews);
                break;
            case 'refunded':
            case 'refund requested':
                $settle($bookedAt->addDay());
                $this->refund($booking, $customer, $manager, $bookedAt->addDays(3), approve: $outcome === 'refunded');
                break;
        }
    }

    /**
     * Get the first option of the listing at that place in its type's list.
     *
     * @param  Scenario  $scenario
     */
    private function optionOf(array $scenario): Option
    {
        $item = Item::query()->where('item_type', $scenario['type'])->orderBy('id')->skip($scenario['listing'])->firstOrFail();

        return $item->options()->orderBy('id')->firstOrFail();
    }

    private function day(int $daysFromToday): string
    {
        return CarbonImmutable::today('Asia/Manila')->addDays($daysFromToday)->toDateString();
    }

    private function pay(Booking $booking, User $staff, CarbonImmutable $at, Money $amount, PaymentMethod $method): void
    {
        $this->as($staff, $at, fn () => $this->payments->recordByStaff($booking, $amount, $method, $at, $staff));
    }

    /**
     * Settle the balance at the desk and check the guest in.
     *
     * @param  callable(CarbonImmutable): void  $settle
     */
    private function checkIn(Booking $booking, User $staff, int $startsOn, callable $settle): void
    {
        $arrivedAt = $this->daysFromToday($startsOn, 15);

        $settle($arrivedAt);
        $this->as($staff, $arrivedAt, fn () => $this->fulfilment->checkInByHand($booking, $staff));
    }

    /**
     * Serve the guest, and add their review where the plan has reviews: a
     * stay ends on its check-out day, a visa two weeks after it was booked.
     *
     * @param  Scenario  $scenario
     * @param  callable(CarbonImmutable): void  $settle
     * @param  list<array{rating: int, title: string, content: string}>  $reviews
     */
    private function complete(Tenant $tenant, array $scenario, Booking $booking, User $staff, User $customer, callable $settle, array $reviews): void
    {
        if (isset($scenario['starts'], $scenario['nights'])) {
            $this->checkIn($booking, $staff, $scenario['starts'], $settle);
            $endsOn = $scenario['starts'] + $scenario['nights'];
        } else {
            $endsOn = $scenario['booked'] + 14;
            $settle($this->daysFromToday($endsOn, 10));
        }

        $this->as($staff, $this->daysFromToday($endsOn, 12), fn (): Booking => $this->fulfilment->markCompleted($booking));

        $review = $reviews[$scenario['review'] ?? -1] ?? null;

        if ($review === null || ! $tenant->hasFeature(PlanFeature::Reviews)) {
            return;
        }

        $item = Item::query()->findOrFail($booking->lines()->firstOrFail()->item_id);

        $this->as($customer, $this->daysFromToday($endsOn + 1, 19), fn () => $this->reviews->submit($booking, $item, $customer, $review['rating'], $review['title'], $review['content']));
    }

    /**
     * Ask for all the money back and, if approved, hand it back at the desk.
     */
    private function refund(Booking $booking, User $customer, User $manager, CarbonImmutable $askedAt, bool $approve): void
    {
        $refund = $this->as($customer, $askedAt, fn () => $this->refunds->request($booking, $booking->total, 'My travel dates changed and I can no longer go.', $customer));

        if ($approve) {
            $this->as($manager, $askedAt->addDay(), fn () => $this->refunds->processByHand($this->refunds->approve($refund, $manager)));
        }
    }

    /**
     * Save two tours and a hotel for each of the customers.
     *
     * @param  list<User>  $customers
     */
    private function fillWishlists(array $customers): void
    {
        $tours = Item::query()->where('item_type', ItemType::Tour)->orderBy('id')->get();
        $hotels = Item::query()->where('item_type', ItemType::Hotel)->orderBy('id')->get();

        foreach ($customers as $index => $customer) {
            foreach ([$tours[$index], $tours[$index + 3], $hotels[$index]] as $item) {
                $this->wishlists->save($customer, $item);
            }
        }
    }
}
