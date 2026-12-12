<?php

namespace App\Http\Resources\V1;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Arr;

/**
 * A list in the customer API. Given a paginator it answers
 * `{data, links, meta}`: `links` holds the first, last, previous and next
 * page URLs, and `meta` the page numbers and totals. Laravel's `meta.links`
 * (page buttons with HTML labels, made for a web page) is left out.
 */
class ApiResourceCollection extends AnonymousResourceCollection
{
    /**
     * Customize the pagination information for the resource.
     *
     * @param  array<string, mixed>  $paginated
     * @param  array{links: array<string, string|null>, meta: array<string, mixed>}  $default
     * @return array{links: array<string, string|null>, meta: array<string, mixed>}
     */
    public function paginationInformation(Request $request, array $paginated, array $default): array
    {
        $default['meta'] = Arr::except($default['meta'], ['links']);

        return $default;
    }
}
