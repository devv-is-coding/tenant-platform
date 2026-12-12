<?php

namespace App\Http\Resources\V1;

use Illuminate\Http\Resources\Json\JsonResource;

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
}
