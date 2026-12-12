<?php

use App\Actions\Customers\ReleaseCustomerTransferAction;
use App\Enums\AuditAction;
use App\Enums\CustomerTransferStatus;
use App\Enums\Role;
use App\Models\AuditEvent;
use App\Models\CustomerTransfer;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Testing\TestResponse;

/**
 * Ask, from the given agency's app, to move the customer there.
 */
function askToMove(Tenant $to, User $customer, string $password = 'password'): TestResponse
{
    return callApi($to, 'POST', 'auth/transfer-requests', ['email' => $customer->email, 'password' => $password]);
}

/**
 * The given agency's audit actions, oldest first.
 *
 * @return list<string>
 */
function auditActionsOf(Tenant $tenant): array
{
    return withinTenant($tenant, fn (): array => AuditEvent::query()->oldest('id')->get()->map(fn (AuditEvent $event): string => $event->action->value)->all());
}

beforeEach(function () {
    fakeFirebase();
    $this->dumaguete = tenantOnDomain();
    $this->tanjay = tenantOnDomain();
    $this->customer = User::factory()->role(Role::Customer)->for($this->dumaguete)->create();
});

test('another agency\'s customer asks to move here with their password, and the new agency\'s log says so', function () {
    $response = askToMove($this->tanjay, $this->customer)
        ->assertCreated()
        ->assertJsonPath('data.transfer.status', 'pending')
        ->assertJsonPath('data.transfer.from_agency.name', $this->dumaguete->name)
        ->assertJsonPath('data.transfer.to_agency.name', $this->tanjay->name);

    expect($response->json('data.token'))->toBeString()
        ->and(CustomerTransfer::sole()->only(['user_id', 'from_tenant_id', 'to_tenant_id', 'pending_for_user_id']))->toBe([
            'user_id' => $this->customer->id,
            'from_tenant_id' => $this->dumaguete->id,
            'to_tenant_id' => $this->tanjay->id,
            'pending_for_user_id' => $this->customer->id,
        ])
        ->and(auditActionsOf($this->tanjay))->toBe([AuditAction::CustomerTransferRequested->value]);
});

test('asking needs the right credentials of a customer', function (Closure $who, string $password) {
    askToMove($this->tanjay, $who($this), $password)
        ->assertUnauthorized()
        ->assertJsonPath('error.code', 'invalid_credentials');

    expect(CustomerTransfer::count())->toBe(0);
})->with([
    'a wrong password' => [fn ($test) => $test->customer, 'wrong-password'],
    'a member of staff' => [fn ($test) => User::factory()->role(Role::Staff)->for($test->dumaguete)->create(), 'password'],
]);

test('a customer can ask with a firebase sign-in too', function () {
    $firebase = fakeFirebase();
    $identity = $firebase->addUser($this->customer->email);
    $this->customer->forceFill(['firebase_uid' => $identity->uid])->save();

    callApi($this->tanjay, 'POST', 'auth/transfer-requests', ['id_token' => $firebase->idTokenFor($identity)])
        ->assertCreated()
        ->assertJsonPath('data.transfer.status', 'pending');
});

test('asking again here returns the same request, and asking another agency is refused cleanly', function () {
    $first = askToMove($this->tanjay, $this->customer)->assertCreated()->json('data.transfer.id');

    askToMove($this->tanjay, $this->customer)->assertOk()->assertJsonPath('data.transfer.id', $first);
    askToMove(tenantOnDomain(), $this->customer)
        ->assertConflict()
        ->assertJsonPath('error.code', 'transfer_already_pending');

    expect(CustomerTransfer::count())->toBe(1);
});

test('a customer of this agency has nothing to ask', function () {
    askToMove($this->dumaguete, $this->customer)
        ->assertConflict()
        ->assertJsonPath('error.code', 'already_with_this_agency');
});

test('the request\'s token follows only that request, here', function () {
    $token = askToMove($this->tanjay, $this->customer)->json('data.token');
    $transfer = CustomerTransfer::sole();
    $appToken = $this->customer->createToken('Pixel 8', ['agency:'.$this->dumaguete->id])->plainTextToken;

    callApi($this->tanjay, 'GET', "auth/transfer-requests/{$transfer->id}", token: $token)
        ->assertOk()
        ->assertJsonPath('data.status', 'pending');
    callApi($this->tanjay, 'GET', "auth/transfer-requests/{$transfer->id}", token: $appToken)->assertNotFound();
    callApi($this->dumaguete, 'GET', "auth/transfer-requests/{$transfer->id}", token: $token)->assertNotFound();
    callApi($this->tanjay, 'GET', "auth/transfer-requests/{$transfer->id}")->assertUnauthorized();
    callApi($this->tanjay, 'GET', 'me', token: $token)->assertUnauthorized();
});

test('the customer withdraws a pending request, once, and may ask again', function () {
    $token = askToMove($this->tanjay, $this->customer)->json('data.token');
    $transfer = CustomerTransfer::sole();

    callApi($this->tanjay, 'DELETE', "auth/transfer-requests/{$transfer->id}", token: $token)
        ->assertOk()
        ->assertJsonPath('data.status', 'cancelled');
    callApi($this->tanjay, 'DELETE', "auth/transfer-requests/{$transfer->id}", token: $token)
        ->assertConflict()
        ->assertJsonPath('error.code', 'transfer_already_decided');

    expect($transfer->fresh()?->pending_for_user_id)->toBeNull()
        ->and(auditActionsOf($this->tanjay))->toBe([AuditAction::CustomerTransferRequested->value, AuditAction::CustomerTransferCancelled->value]);
    askToMove($this->tanjay, $this->customer)->assertCreated();
});

test('once released, the request\'s token dies and the customer signs in to the new agency\'s app', function () {
    $token = askToMove($this->tanjay, $this->customer)->json('data.token');
    $transfer = CustomerTransfer::sole();
    $manager = User::factory()->role(Role::Manager)->for($this->dumaguete)->create();

    withinTenant($this->dumaguete, fn () => app(ReleaseCustomerTransferAction::class)->release($manager, $transfer));

    expect($transfer->fresh()?->status)->toBe(CustomerTransferStatus::Released);
    callApi($this->tanjay, 'GET', "auth/transfer-requests/{$transfer->id}", token: $token)->assertUnauthorized();
    callApi($this->tanjay, 'POST', 'auth/login', ['email' => $this->customer->email, 'password' => 'password', 'device_name' => 'Pixel 8'])->assertOk();
});

test('the request\'s token is not listed among the customer\'s devices', function () {
    askToMove($this->tanjay, $this->customer);
    $appToken = $this->customer->createToken('Pixel 8', ['agency:'.$this->dumaguete->id])->plainTextToken;

    callApi($this->dumaguete, 'GET', 'auth/sessions', token: $appToken)
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.device', 'Pixel 8');
});
