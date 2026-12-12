<?php

namespace App\Http\Controllers\Api\V1;

use App\Actions\Customers\CustomerAccountSync;
use App\Actions\Customers\RequestCustomerTransferAction;
use App\Http\Controllers\Controller;
use App\Http\Resources\V1\TransferRequestResource;
use App\Models\CustomerTransfer;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Firebase\FirebaseAccounts;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * A customer of another agency asking to move to this one (CU-3). They hold
 * no token here, so asking is proven by their credentials, and answered with
 * a token good only for following that one request: its status and
 * withdrawing it. The token dies with every other one when the old agency
 * releases them, and they then sign in here as usual.
 */
class TransferRequestController extends Controller
{
    public function store(Request $request, CustomerAccountSync $accounts, FirebaseAccounts $firebase, RequestCustomerTransferAction $transfers): JsonResponse
    {
        $input = $request->validate([
            'email' => ['required_without:id_token', 'nullable', 'string', 'email'],
            'password' => ['required_with:email', 'nullable', 'string'],
            'id_token' => ['required_without:email', 'nullable', 'string'],
        ]);

        $customer = isset($input['email'])
            ? $accounts->provenCustomer($input['email'], (string) $input['password'])
            : $accounts->provenCustomerFromFirebase($firebase->verifyIdToken((string) $input['id_token']));

        ['transfer' => $transfer, 'created' => $created] = $transfers->request($customer, $this->agency());

        return response()->json([
            'data' => [
                'token' => $customer->createToken('Transfer request', ["transfer:{$transfer->id}"])->plainTextToken,
                'transfer' => TransferRequestResource::make($transfer),
            ],
        ], $created ? 201 : 200);
    }

    public function show(Request $request, int $transfer): TransferRequestResource
    {
        return TransferRequestResource::make($this->ownTransfer($request, $transfer));
    }

    public function destroy(Request $request, int $transfer, RequestCustomerTransferAction $transfers): TransferRequestResource
    {
        $customer = $this->customer($request);

        return TransferRequestResource::make($transfers->cancel($customer, $this->ownTransfer($request, $transfer)));
    }

    /**
     * The request the token was issued for, asked about on the agency it
     * was made to. Anything else is not found, so nothing is revealed.
     */
    private function ownTransfer(Request $request, int $id): CustomerTransfer
    {
        $customer = $this->customer($request);

        abort_unless($customer->tokenCan("transfer:{$id}"), 404);

        return CustomerTransfer::query()
            ->whereKey($id)
            ->where('user_id', $customer->id)
            ->where('to_tenant_id', $this->agency()->id)
            ->with(['fromTenant', 'toTenant'])
            ->firstOrFail();
    }

    private function customer(Request $request): User
    {
        $customer = $request->user();
        abort_unless($customer instanceof User, 401);

        return $customer;
    }

    private function agency(): Tenant
    {
        $tenant = tenant();
        abort_unless($tenant instanceof Tenant, 404);

        return $tenant;
    }
}
