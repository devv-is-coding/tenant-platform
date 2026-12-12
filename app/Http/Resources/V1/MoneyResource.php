<?php

namespace App\Http\Resources\V1;

use App\ValueObjects\Money;
use Illuminate\Http\Request;

/**
 * An amount of money, as the customer API always gives one: the exact
 * integer in the currency's minor units, the currency, and the amount
 * written out for showing as it is. Never a float.
 *
 * @mixin Money
 */
class MoneyResource extends ApiResource
{
    /**
     * Transform the resource into an array.
     *
     * @return array{amount_minor: int, currency: string, formatted: string}
     */
    public function toArray(Request $request): array
    {
        return [
            'amount_minor' => $this->minor,
            'currency' => $this->currency,
            'formatted' => $this->format(),
        ];
    }
}
