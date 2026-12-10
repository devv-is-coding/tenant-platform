<?php

namespace App\Services\Chat;

use App\Enums\ItemStatus;
use App\Models\Item;
use App\Models\Settings;
use App\Models\Tenant;
use App\ValueObjects\Money;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Str;

/**
 * What the app's AI assistant may say about an agency (CP-16 Part 3): its
 * published listings, its contacts and its booking rules, with instructions
 * to answer from these facts only. The app hands it to the model as the
 * conversation's grounding; nothing here is private to the agency.
 *
 * Call inside the agency: listings and settings come from its own database.
 */
class AssistantContext
{
    /**
     * The longest description the assistant is given for one listing.
     */
    private const SHORT_DESCRIPTION_LENGTH = 280;

    /**
     * @return array{instructions: string, agency: array{name: string, contacts: array{email: string|null, phone: string|null}}, booking_rules: array{deposit_percentage: int, hold_minutes: int, needs_agency_approval: bool, cancellation_window: null}, listings: list<array{name: string, type: string, description: string|null, from_price: array{amount_minor: int, currency: string, formatted: string}|null}>}
     */
    public function for(Tenant $tenant): array
    {
        $settings = Settings::current();
        $name = $settings->app_display_name ?? $tenant->name ?? $tenant->id;
        $currency = (string) $tenant->currency;

        return [
            'instructions' => $this->instructions($name),
            'agency' => [
                'name' => $name,
                'contacts' => [
                    'email' => $settings->support_email,
                    'phone' => $settings->support_phone,
                ],
            ],
            'booking_rules' => [
                'deposit_percentage' => $settings->deposit_percentage,
                'hold_minutes' => $settings->booking_hold_minutes,
                'needs_agency_approval' => true,
                'cancellation_window' => null,
            ],
            'listings' => $this->listings($currency),
        ];
    }

    /**
     * Published, active listings, each with the price of its cheapest active option.
     *
     * @return list<array{name: string, type: string, description: string|null, from_price: array{amount_minor: int, currency: string, formatted: string}|null}>
     */
    private function listings(string $currency): array
    {
        return array_values(Item::query()
            ->where('item_status', ItemStatus::Published)
            ->where('is_active', true)
            ->withMin(['options as lowest_price_minor' => fn (Builder $options) => $options->where('is_active', true)], 'price_minor')
            ->orderBy('name')
            ->get()
            ->map(function (Item $item) use ($currency): array {
                $lowest = $item->getAttribute('lowest_price_minor');
                $description = $item->description === null ? '' : Str::squish(strip_tags($item->description));

                return [
                    'name' => $item->name,
                    'type' => strtolower($item->item_type->name),
                    'description' => $description === '' ? null : Str::limit($description, self::SHORT_DESCRIPTION_LENGTH),
                    'from_price' => is_numeric($lowest) ? $this->money(Money::ofMinor((int) $lowest, $currency)) : null,
                ];
            })
            ->all());
    }

    /**
     * @return array{amount_minor: int, currency: string, formatted: string}
     */
    private function money(Money $money): array
    {
        return [
            'amount_minor' => $money->minor,
            'currency' => $money->currency,
            'formatted' => $money->format(),
        ];
    }

    private function instructions(string $agencyName): string
    {
        return __('You are the assistant in :agency\'s app. Answer only from the facts given here: the listings, their starting prices, the contacts and the booking rules. Never invent a price, a date, a rule or a listing, and never promise availability. A booking is held for the given minutes and the agency approves it; there is no stated cancellation window, so do not quote one. If the answer is not in these facts, or the customer wants a person, say so plainly and offer "Talk to an agent".', ['agency' => $agencyName]);
    }
}
