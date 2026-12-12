<?php

namespace App\Http\Resources\V1;

use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Support\Str;
use UnitEnum;

/**
 * The base of every customer API resource. A list of them answers in the
 * API's one list shape, `{data, links, meta}` (ApiResourceCollection).
 */
abstract class ApiResource extends JsonResource
{
    /**
     * Create a new anonymous resource collection.
     *
     * @param  mixed  $resource
     */
    protected static function newCollection($resource): ApiResourceCollection
    {
        return new ApiResourceCollection($resource, static::class);
    }

    /**
     * An enum as the API spells it: its case name in snake case, such as
     * `yes_no` for `YesNo`, never its stored number.
     */
    protected static function enumValue(UnitEnum $case): string
    {
        return Str::snake($case->name);
    }
}
