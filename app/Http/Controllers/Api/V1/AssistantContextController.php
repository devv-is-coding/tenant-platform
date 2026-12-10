<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\Tenant;
use App\Services\Chat\AssistantContext;
use Illuminate\Http\JsonResponse;

/**
 * The facts the app's AI assistant answers from. Open to anyone using the
 * app, signed in or not, since it holds only what the agency publishes.
 */
class AssistantContextController extends Controller
{
    public function __invoke(AssistantContext $context): JsonResponse
    {
        $tenant = tenant();
        abort_unless($tenant instanceof Tenant, 404);

        return response()->json(['data' => $context->for($tenant)]);
    }
}
