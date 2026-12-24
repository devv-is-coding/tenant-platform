<?php

namespace App\Http\Requests\Api\V1;

use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Validation\Rule;

/**
 * A page of the agency's catalog in the app, with its filters and sort.
 * Prices are in the currency's minor units, like every amount the API
 * takes or gives.
 */
class ListListingsRequest extends ListRequest
{
    /**
     * The sorts the catalog offers; `newest` when none is asked for.
     */
    public const SORTS = ['newest', 'price', '-price', 'rating', 'name', 'departure'];

    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            ...parent::rules(),
            'type' => ['sometimes', Rule::in(['tour', 'visa', 'hotel'])],
            'min_price' => ['sometimes', 'integer', 'min:0'],
            'max_price' => ['sometimes', 'integer', 'min:0', 'gte:min_price'],
            'search' => ['sometimes', 'string', 'max:100'],
            'locality' => ['sometimes', 'string', 'max:255'],
            'from' => ['sometimes', 'date_format:Y-m-d'],
            'to' => ['sometimes', 'date_format:Y-m-d', 'after_or_equal:from'],
            'sort' => ['sometimes', Rule::in(self::SORTS)],
        ];
    }

    public function sort(): string
    {
        return $this->string('sort', 'newest')->toString();
    }
}
