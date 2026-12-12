<?php

use App\Enums\AuditAction;
use App\Enums\Role;
use App\Enums\TenantStatus;
use App\Events\CustomerRegistered;
use App\Models\AuditEvent;
use App\Models\PersonalAccessToken;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Hash;
use Illuminate\Testing\TestResponse;

use function Pest\Laravel\postJson;

/**
 * Call one of the agency's sign-up or sign-in endpoints, as its app does.
 *
 * @param  array<string, mixed>  $body
 */
function postToAuth(Tenant $tenant, string $endpoint, array $body): TestResponse
{
    tenancy()->end();

    return postJson("http://{$tenant->id}.localhost/api/v1/auth/{$endpoint}", [...$body, 'device_name' => 'Pixel 8']);
}

function customerOf(Tenant $tenant, string $email, string $password = 'password'): User
{
    return User::factory()->role(Role::Customer)->for($tenant)->create(['email' => $email, 'password' => $password]);
}

/**
 * The agency a token from a sign-in response is bound to.
 */
function tokenBindsTo(TestResponse $response, Tenant $tenant): bool
{
    return PersonalAccessToken::findToken($response->json('data.token'))?->can('agency:'.$tenant->id) === true;
}

// Sign-up

test('signing up makes the account here and in firebase, and firebase sends the verification email', function () {
    $firebase = fakeFirebase();
    $agency = tenantOnDomain();
    Event::fake([CustomerRegistered::class]);

    $response = postToAuth($agency, 'register', [
        'first_name' => 'Maria',
        'last_name' => 'Santos',
        'email' => 'maria@example.com',
        'password' => 'a-strong-password',
        'password_confirmation' => 'a-strong-password',
    ])->assertCreated()->assertJsonPath('data.user.email', 'maria@example.com')->assertJsonPath('data.user.email_verified', false);

    $customer = User::query()->where('email', 'maria@example.com')->sole();
    $firebaseUser = $firebase->findByEmail('maria@example.com');

    expect($customer)
        ->role->toBe(Role::Customer)
        ->tenant_id->toBe($agency->id)
        ->firebase_uid->toBe($firebaseUser->uid)
        ->and($firebase->passwordOf($firebaseUser->uid))->toBe('a-strong-password')
        ->and($firebaseUser->displayName)->toBe('Maria Santos')
        ->and($firebase->sentEmailVerifications)->toBe(['maria@example.com'])
        ->and(tokenBindsTo($response, $agency))->toBeTrue();
    Event::assertDispatched(CustomerRegistered::class, fn (CustomerRegistered $event) => $event->customer->is($customer));
});

test('signing up with an email that already has an account here is refused', function () {
    $firebase = fakeFirebase();
    $agency = tenantOnDomain();
    customerOf(tenantOnDomain(), 'maria@example.com');

    postToAuth($agency, 'register', [
        'first_name' => 'Maria', 'last_name' => 'Santos', 'email' => 'maria@example.com',
        'password' => 'a-strong-password', 'password_confirmation' => 'a-strong-password',
    ])->assertUnprocessable()->assertJsonValidationErrors('email');
});

test('signing up with an email firebase already has is refused, leaving that firebase password alone', function () {
    $firebase = fakeFirebase();
    $agency = tenantOnDomain();
    $existing = $firebase->addUser('maria@example.com', 'her-own-password');

    postToAuth($agency, 'register', [
        'first_name' => 'Maria', 'last_name' => 'Santos', 'email' => 'maria@example.com',
        'password' => 'a-strong-password', 'password_confirmation' => 'a-strong-password',
    ])->assertConflict()->assertJsonPath('error.code', 'email_in_use');

    expect(User::query()->where('email', 'maria@example.com')->exists())->toBeFalse()
        ->and($firebase->passwordOf($existing->uid))->toBe('her-own-password');
});

test('signing up while firebase is unreachable makes nothing', function () {
    $firebase = fakeFirebase();
    $agency = tenantOnDomain();
    $firebase->goOffline();

    postToAuth($agency, 'register', [
        'first_name' => 'Maria', 'last_name' => 'Santos', 'email' => 'maria@example.com',
        'password' => 'a-strong-password', 'password_confirmation' => 'a-strong-password',
    ])->assertServiceUnavailable()->assertJsonPath('error.code', 'firebase_unavailable');

    expect(User::query()->where('email', 'maria@example.com')->exists())->toBeFalse();
});

// Email and password sign-in

test('a password reset through firebase works here, and the old password stops working', function () {
    $firebase = fakeFirebase();
    $agency = tenantOnDomain();
    $identity = $firebase->addUser('maria@example.com', 'old-password');
    $customer = User::factory()->role(Role::Customer)->for($agency)->firebase($identity->uid)
        ->create(['email' => 'maria@example.com', 'password' => 'old-password']);
    $firebase->updatePassword($identity->uid, 'new-password');

    $response = postToAuth($agency, 'login', ['email' => 'maria@example.com', 'password' => 'new-password'])
        ->assertOk()->assertJsonPath('data.user.email', 'maria@example.com');

    expect(Hash::check('new-password', $customer->refresh()->password))->toBeTrue()
        ->and(tokenBindsTo($response, $agency))->toBeTrue();
    postToAuth($agency, 'login', ['email' => 'maria@example.com', 'password' => 'old-password'])
        ->assertUnauthorized()->assertJsonPath('error.code', 'invalid_credentials');
    tenancy()->initialize($agency);
    expect(AuditEvent::query()->where('action', AuditAction::AuthLogin)->where('actor_id', $customer->id)->value('context'))
        ->toBe(['method' => 'password', 'device' => 'Pixel 8']);
});

test('while firebase is unreachable the password kept here decides', function () {
    $firebase = fakeFirebase();
    $agency = tenantOnDomain();
    customerOf($agency, 'maria@example.com', 'kept-password');
    $firebase->goOffline();

    postToAuth($agency, 'login', ['email' => 'maria@example.com', 'password' => 'kept-password'])->assertOk();
    postToAuth($agency, 'login', ['email' => 'maria@example.com', 'password' => 'wrong-password'])
        ->assertUnauthorized()->assertJsonPath('error.code', 'invalid_credentials');
});

test('a customer whose firebase user was deleted gets it back on a correct password', function () {
    $firebase = fakeFirebase();
    $agency = tenantOnDomain();
    $customer = User::factory()->role(Role::Customer)->for($agency)->firebase('fb-deleted')
        ->create(['email' => 'maria@example.com', 'password' => 'kept-password']);

    postToAuth($agency, 'login', ['email' => 'maria@example.com', 'password' => 'kept-password'])->assertOk();

    $recreated = $firebase->findByEmail('maria@example.com');
    expect($recreated)->not->toBeNull()
        ->and($customer->refresh()->firebase_uid)->toBe($recreated->uid)
        ->and($firebase->passwordOf($recreated->uid))->toBe('kept-password');
});

test('an account that exists only in firebase is made here on a correct password', function () {
    $firebase = fakeFirebase();
    $agency = tenantOnDomain();
    Event::fake([CustomerRegistered::class]);
    $identity = $firebase->addUser('maria@example.com', 'her-password', displayName: 'Maria Clara Santos');

    postToAuth($agency, 'login', ['email' => 'maria@example.com', 'password' => 'her-password'])->assertOk();

    expect(User::query()->where('email', 'maria@example.com')->sole())
        ->firebase_uid->toBe($identity->uid)
        ->tenant_id->toBe($agency->id)
        ->first_name->toBe('Maria Clara')
        ->last_name->toBe('Santos');
    Event::assertDispatched(CustomerRegistered::class);
});

test('another agency\'s customer is told so only once the password is proven', function () {
    $firebase = fakeFirebase();
    $agency = tenantOnDomain();
    $identity = $firebase->addUser('maria@example.com', 'her-password');
    User::factory()->role(Role::Customer)->for(tenantOnDomain())->firebase($identity->uid)
        ->create(['email' => 'maria@example.com', 'password' => 'her-password']);

    postToAuth($agency, 'login', ['email' => 'maria@example.com', 'password' => 'wrong-password'])
        ->assertUnauthorized()->assertJsonPath('error.code', 'invalid_credentials');
    postToAuth($agency, 'login', ['email' => 'maria@example.com', 'password' => 'her-password'])
        ->assertConflict()->assertJsonPath('error.code', 'account_belongs_to_another_agency');
});

test('staff cannot sign in to the customer api, even with their right password', function (Role $role) {
    $firebase = fakeFirebase();
    $agency = tenantOnDomain();
    User::factory()->role($role)->for($agency)->create(['email' => 'staff@example.com', 'password' => 'password']);
    $firebase->addUser('staff@example.com', 'password');

    postToAuth($agency, 'login', ['email' => 'staff@example.com', 'password' => 'password'])
        ->assertUnauthorized()->assertJsonPath('error.code', 'invalid_credentials');
})->with([Role::Staff, Role::Manager, Role::Admin]);

test('a deactivated customer is refused', function () {
    $firebase = fakeFirebase();
    $agency = tenantOnDomain();
    $identity = $firebase->addUser('maria@example.com', 'password');
    User::factory()->role(Role::Customer)->for($agency)->inactive()->firebase($identity->uid)->create(['email' => 'maria@example.com']);

    postToAuth($agency, 'login', ['email' => 'maria@example.com', 'password' => 'password'])
        ->assertForbidden()->assertJsonPath('error.code', 'account_inactive');
});

// Firebase and Google tokens

test('a first google sign-in makes a verified account', function () {
    $firebase = fakeFirebase();
    $agency = tenantOnDomain();
    $googleToken = $firebase->googleIdToken('maria@gmail.com', displayName: 'Maria Santos');

    $response = postToAuth($agency, 'google', ['id_token' => $googleToken])
        ->assertOk()->assertJsonPath('data.user.email_verified', true);

    expect(User::query()->where('email', 'maria@gmail.com')->sole())
        ->firebase_uid->toBe($firebase->findByEmail('maria@gmail.com')->uid)
        ->first_name->toBe('Maria')
        ->and(tokenBindsTo($response, $agency))->toBeTrue();
});

test('a firebase sign-in with a verified email links the account already here', function () {
    $firebase = fakeFirebase();
    $agency = tenantOnDomain();
    $customer = customerOf($agency, 'maria@example.com');
    $identity = $firebase->addUser('maria@example.com', provider: 'google.com');

    postToAuth($agency, 'firebase', ['id_token' => $firebase->idTokenFor($identity)])->assertOk();

    expect($customer->refresh()->firebase_uid)->toBe($identity->uid)
        ->and(User::query()->where('email', 'maria@example.com')->count())->toBe(1);
});

test('a firebase sign-in with an unverified email cannot take over the account already here', function () {
    $firebase = fakeFirebase();
    $agency = tenantOnDomain();
    $customer = customerOf($agency, 'maria@example.com');
    $identity = $firebase->addUser('maria@example.com', emailVerified: false);

    postToAuth($agency, 'firebase', ['id_token' => $firebase->idTokenFor($identity)])
        ->assertConflict()->assertJsonPath('error.code', 'email_not_verified');

    expect($customer->refresh()->firebase_uid)->toBeNull();
});

test('a new email and password user from the app gets an account, unverified until firebase says so', function () {
    $firebase = fakeFirebase();
    $agency = tenantOnDomain();
    $identity = $firebase->addUser('maria@example.com', emailVerified: false, displayName: 'Maria Santos');

    postToAuth($agency, 'firebase', ['id_token' => $firebase->idTokenFor($identity)])
        ->assertOk()->assertJsonPath('data.user.email_verified', false);

    expect(User::query()->where('firebase_uid', $identity->uid)->exists())->toBeTrue();
});

test('a guest session gets no account', function () {
    $firebase = fakeFirebase();
    $agency = tenantOnDomain();
    postToAuth($agency, 'firebase', ['id_token' => $firebase->anonymousIdToken()])
        ->assertForbidden()->assertJsonPath('error.code', 'anonymous_not_allowed');

    expect(User::query()->where('role', Role::Customer)->exists())->toBeFalse();
});

test('a firebase sign-in with a staff email is refused and the account left alone', function () {
    $firebase = fakeFirebase();
    $agency = tenantOnDomain();
    $staff = User::factory()->role(Role::Admin)->for($agency)->create(['email' => 'admin@example.com']);
    $identity = $firebase->addUser('admin@example.com', provider: 'google.com');

    postToAuth($agency, 'firebase', ['id_token' => $firebase->idTokenFor($identity)])
        ->assertForbidden()->assertJsonPath('error.code', 'account_not_allowed');

    expect($staff->refresh()->firebase_uid)->toBeNull();
});

test('a firebase sign-in for another agency\'s customer is refused', function () {
    $firebase = fakeFirebase();
    $agency = tenantOnDomain();
    $identity = $firebase->addUser('maria@example.com');
    User::factory()->role(Role::Customer)->for(tenantOnDomain())->firebase($identity->uid)->create(['email' => 'maria@example.com']);

    postToAuth($agency, 'firebase', ['id_token' => $firebase->idTokenFor($identity)])
        ->assertConflict()->assertJsonPath('error.code', 'account_belongs_to_another_agency');
});

test('a token that does not verify is refused', function (string $endpoint) {
    $firebase = fakeFirebase();
    $agency = tenantOnDomain();
    postToAuth($agency, $endpoint, ['id_token' => 'forged'])
        ->assertUnauthorized()->assertJsonPath('error.code', 'invalid_firebase_token');
})->with(['firebase', 'google']);

test('an email changed in the app through firebase follows here at the next sign-in', function () {
    $firebase = fakeFirebase();
    $agency = tenantOnDomain();
    $identity = $firebase->addUser('maria.new@example.com');
    $customer = User::factory()->role(Role::Customer)->for($agency)->firebase($identity->uid)->create(['email' => 'maria@example.com']);

    postToAuth($agency, 'firebase', ['id_token' => $firebase->idTokenFor($identity)])
        ->assertOk()->assertJsonPath('data.user.email', 'maria.new@example.com');

    expect($customer->refresh()->email)->toBe('maria.new@example.com');
});

test('every sign-in endpoint is throttled by address', function () {
    $firebase = fakeFirebase();
    $agency = tenantOnDomain();
    foreach (range(1, 10) as $attempt) {
        postToAuth($agency, 'login', ['email' => 'nobody@example.com', 'password' => 'wrong-password'])->assertUnauthorized();
    }

    postToAuth($agency, 'login', ['email' => 'nobody@example.com', 'password' => 'wrong-password'])
        ->assertTooManyRequests()->assertJsonPath('error.code', 'too_many_requests');
});

test('a suspended agency\'s customers still sign in and out, but nobody signs up', function () {
    $firebase = fakeFirebase();
    $agency = tenantOnDomain(TenantStatus::Suspended);
    customerOf($agency, 'maria@example.com');

    $token = postToAuth($agency, 'login', ['email' => 'maria@example.com', 'password' => 'password'])
        ->assertOk()
        ->json('data.token');
    app('auth')->forgetGuards();
    postJson("http://{$agency->id}.localhost/api/v1/auth/logout", [], ['Authorization' => "Bearer {$token}"])->assertNoContent();

    postToAuth($agency, 'register', ['first_name' => 'Juan', 'last_name' => 'Cruz', 'email' => 'juan@example.com', 'password' => 'a-long-password'])
        ->assertForbidden()
        ->assertJsonPath('error.code', 'agency_read_only');
    postToAuth($agency, 'google', ['id_token' => $firebase->googleIdToken('juan@gmail.com', displayName: 'Juan Cruz')])
        ->assertForbidden()
        ->assertJsonPath('error.code', 'agency_read_only');

    expect(User::query()->where('tenant_id', $agency->id)->count())->toBe(1);
});
