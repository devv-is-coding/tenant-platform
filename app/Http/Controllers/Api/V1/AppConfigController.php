<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Resources\V1\AppConfigResource;
use App\Models\Tenant;

/**
 * What the agency's app reads as it opens: its look, contacts, currency,
 * status and plan features. Open to anyone and never plan-gated, since the
 * app needs it to know what to show before anyone signs in.
 */
class AppConfigController extends Controller
{
    public function __invoke(): AppConfigResource
    {
        $tenant = tenant();
        abort_unless($tenant instanceof Tenant, 404);

        return AppConfigResource::make($tenant);
    }
}
