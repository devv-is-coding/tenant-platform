<?php

namespace App\Http\Controllers\Api\V1;

use App\Actions\Customers\CustomerAccountSync;
use App\Enums\AuditAction;
use App\Enums\Role;
use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\RegisterRequest;
use App\Http\Resources\V1\MeResource;
use App\Models\User;
use App\Services\Audit\AuditRecorder;
use App\Services\Firebase\FirebaseAccounts;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Signs customers up and in to the agency's app, handing back a token bound
 * to this agency. Four ways in, all ending in the same account: our email and
 * password, a Firebase ID token (email and password or Google, signed in by
 * the Firebase SDK), or a plain Google ID token.
 */
class AuthController extends Controller
{
    public function __construct(
        private CustomerAccountSync $accounts,
        private AuditRecorder $auditRecorder,
    ) {}

    public function register(RegisterRequest $request): JsonResponse
    {
        /** @var array{first_name: string, middle_name?: string|null, last_name: string, contact_number?: string|null, email: string, password: string, device_name: string} $input */
        $input = $request->validated();

        return $this->signedIn($this->accounts->register($input), $input['device_name'], 'register', 201);
    }

    public function login(Request $request): JsonResponse
    {
        $input = $request->validate([
            'email' => ['required', 'string', 'email'],
            'password' => ['required', 'string'],
            'device_name' => ['required', 'string', 'max:255'],
        ]);

        return $this->signedIn($this->accounts->signIn($input['email'], $input['password']), $input['device_name'], 'password');
    }

    public function firebase(Request $request, FirebaseAccounts $firebase): JsonResponse
    {
        $input = $request->validate($this->tokenRules());

        return $this->signedIn($this->accounts->fromFirebase($firebase->verifyIdToken($input['id_token'])), $input['device_name'], 'firebase');
    }

    public function google(Request $request, FirebaseAccounts $firebase): JsonResponse
    {
        $input = $request->validate($this->tokenRules());

        return $this->signedIn($this->accounts->fromFirebase($firebase->signInWithGoogleIdToken($input['id_token'])), $input['device_name'], 'google');
    }

    /**
     * Have Firebase send its password reset email. The answer is the same
     * whether or not an account has the email. A customer of this agency
     * with no Firebase user yet, such as a walk-in guest, gets one first.
     */
    public function forgotPassword(Request $request, FirebaseAccounts $firebase): JsonResponse
    {
        $input = $request->validate(['email' => ['required', 'string', 'email']]);

        $customer = User::query()
            ->where('email', $input['email'])
            ->where('role', Role::Customer)
            ->where('tenant_id', tenant()?->getTenantKey())
            ->first();

        if ($customer !== null) {
            $this->accounts->ensureFirebaseUser($customer);
        }

        $firebase->sendPasswordReset($input['email']);

        return response()->json(['data' => ['message' => __('If an account has this email, a link to reset its password is on its way.')]], 202);
    }

    /**
     * @return array<string, array<int, string>>
     */
    private function tokenRules(): array
    {
        return [
            'id_token' => ['required', 'string'],
            'device_name' => ['required', 'string', 'max:255'],
        ];
    }

    /**
     * Issue the customer a token bound to this agency, and record the sign-in.
     */
    private function signedIn(User $customer, string $deviceName, string $method, int $status = 200): JsonResponse
    {
        $token = $customer->createToken($deviceName, ['agency:'.tenant()?->getTenantKey()])->plainTextToken;

        $this->auditRecorder->recordTenantEvent(
            AuditAction::AuthLogin,
            $customer,
            __(':name signed in to the app.', ['name' => $customer->full_name]),
            subject: $customer,
            context: ['method' => $method, 'device' => $deviceName],
        );

        return response()->json([
            'data' => [
                'token' => $token,
                'user' => MeResource::make($customer),
            ],
        ], $status);
    }
}
