<?php

namespace App\Services\Payment;

use App\Models\Booking;
use App\Models\Payment;
use App\ValueObjects\Money;
use Carbon\CarbonImmutable;
use InvalidArgumentException;
use Stripe\Exception\ApiErrorException;

/**
 * Records the card payments Stripe took but the agency never heard about,
 * because the webhook did not arrive (capstone `backfill_missing_payments`,
 * CP-11): a manager asks, and every booking that still owes and has a Stripe
 * invoice with no payment against it is checked with Stripe.
 *
 * A paid invoice is recorded exactly as the webhook would record it, under
 * the same key (PaymentService::stripeInvoiceKey()), so a webhook arriving
 * late, or a second sync, writes nothing more. A booking's money is never set
 * here: the payment is written, and the booking recomputes from its ledger.
 *
 * Stripe is called once per booking checked, outside any transaction
 * (StripeGateway). An invoice Stripe cannot answer for is counted as failed
 * and reported, and the rest are still checked.
 */
class StripePaymentSync
{
    public function __construct(
        private StripeGateway $gateway,
        private PaymentService $payments,
    ) {}

    /**
     * Check the agency's unrecorded Stripe invoices and record the paid ones.
     *
     * @return array{checked: int, recorded: int, failed: int}
     */
    public function recordMissingPayments(): array
    {
        $unrecorded = $this->bookingsWithUnrecordedInvoices();
        $recorded = 0;
        $failed = 0;

        foreach ($unrecorded as $booking) {
            try {
                $recorded += (int) $this->recordIfPaid($booking, (string) $booking->stripe_invoice_id);
            } catch (ApiErrorException|InvalidArgumentException $refused) {
                report($refused);
                $failed++;
            }
        }

        return ['checked' => count($unrecorded), 'recorded' => $recorded, 'failed' => $failed];
    }

    /**
     * Get the bookings that still owe and have a Stripe invoice no payment
     * was recorded for. A booking paid in full has nothing left for Stripe to
     * settle, so it is not asked about.
     *
     * @return list<Booking>
     */
    private function bookingsWithUnrecordedInvoices(): array
    {
        $owing = Booking::query()
            ->whereNotNull('stripe_invoice_id')
            ->whereColumn('amount_paid_minor', '<', 'total_minor')
            ->oldest('id')
            ->get();

        // Deleted payments count: their invoice was recorded once already.
        $recorded = Payment::withTrashed()
            ->whereIn('idempotency_key', $owing->map(fn (Booking $booking): string => PaymentService::stripeInvoiceKey((string) $booking->stripe_invoice_id)))
            ->pluck('idempotency_key')
            ->all();

        return array_values($owing
            ->reject(fn (Booking $booking): bool => in_array(PaymentService::stripeInvoiceKey((string) $booking->stripe_invoice_id), $recorded, true))
            ->all());
    }

    /**
     * Record the invoice's payment if Stripe says it was paid.
     *
     * @throws ApiErrorException when Stripe refuses
     * @throws InvalidArgumentException when the payment cannot be recorded against the booking
     */
    private function recordIfPaid(Booking $booking, string $invoiceId): bool
    {
        $invoice = $this->gateway->retrieveInvoice($invoiceId);

        if ($invoice['status'] !== 'paid' || $invoice['amount_paid'] <= 0) {
            return false;
        }

        $this->payments->recordFromGateway(
            $booking,
            Money::ofMinor($invoice['amount_paid'], strtoupper($invoice['currency'])),
            PaymentService::stripeInvoiceKey($invoice['id']),
            $invoice['paid_at'] !== null ? CarbonImmutable::createFromTimestamp($invoice['paid_at']) : now(),
            $this->gateway->paymentIntentOfInvoice($invoice['id']),
        );

        return true;
    }
}
