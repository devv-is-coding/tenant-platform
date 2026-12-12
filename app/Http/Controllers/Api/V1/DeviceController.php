<?php

namespace App\Http\Controllers\Api\V1;

use App\Actions\Auth\SignOutEverywhereAction;
use App\Enums\AuditAction;
use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\ListRequest;
use App\Http\Resources\V1\DeviceResource;
use App\Models\PersonalAccessToken;
use App\Models\User;
use App\Services\Audit\AuditRecorder;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;

/**
 * The devices a customer is signed in to the app on, and signing out of all
 * of them but this one.
 */
class DeviceController extends Controller
{
    public function index(ListRequest $request): AnonymousResourceCollection
    {
        return DeviceResource::collection($this->customer($request)->tokens()->where('abilities', 'not like', '%"transfer:%')->latest('last_used_at')->latest('id')->paginate($request->perPage()));
    }

    public function logoutOthers(Request $request, SignOutEverywhereAction $signOut, AuditRecorder $auditRecorder): JsonResponse
    {
        $customer = $this->customer($request);
        $current = $customer->currentAccessToken();

        $signedOut = $signOut->forUser($customer, keepTokenId: $current instanceof PersonalAccessToken ? $current->id : null);

        $auditRecorder->recordTenantEvent(
            AuditAction::AuthLogout,
            $customer,
            __(':name signed out of the app on every other device.', ['name' => $customer->full_name]),
            subject: $customer,
            context: ['scope' => 'other_devices', 'signed_out' => $signedOut],
        );

        return response()->json(['data' => ['signed_out' => $signedOut]]);
    }

    /**
     * @throws AuthenticationException
     */
    private function customer(Request $request): User
    {
        $customer = $request->user();

        if (! $customer instanceof User) {
            throw new AuthenticationException;
        }

        return $customer;
    }
}
