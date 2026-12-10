<?php

use App\Enums\AuditAction;
use App\Enums\ChatRequestStatus;
use App\Enums\Role;
use App\Models\AuditEvent;
use App\Models\ChatRequest;
use App\Models\PersonalAccessToken;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Firebase\FirebaseIdentity;
use Illuminate\Support\Facades\Hash;
use Tests\Support\FakeFirebaseAccounts;

function auditedAction(Tenant $tenant, AuditAction $action): ?AuditEvent
{
    tenancy()->initialize($tenant);

    return AuditEvent::query()->where('action', $action)->first();
}

/**
 * Maria, a customer of a new agency, signed in to its app on her Pixel, with
 * her Firebase user in a fake Firebase.
 *
 * @return array{FakeFirebaseAccounts, Tenant, FirebaseIdentity, User, string}
 */
function signedInMaria(): array
{
    $firebase = fakeFirebase();
    $agency = tenantOnDomain();
    $identity = $firebase->addUser('maria@example.com', 'current-password', displayName: 'Maria Santos');
    $customer = User::factory()->role(Role::Customer)->for($agency)->firebase($identity->uid)->create([
        'email' => 'maria@example.com',
        'password' => 'current-password',
        'first_name' => 'Maria',
        'middle_name' => null,
        'last_name' => 'Santos',
    ]);
    $token = $customer->createToken('Pixel 8', ['agency:'.$agency->id])->plainTextToken;

    return [$firebase, $agency, $identity, $customer, $token];
}

test('the account shows a verification and an email change made in the app through firebase', function () {
    [$firebase, $agency, $identity, $customer, $token] = signedInMaria();
    $customer->forceFill(['email_verified_at' => null])->save();
    $firebase->deleteUser($identity->uid);
    $moved = $firebase->addUser('maria.new@example.com');
    $customer->forceFill(['firebase_uid' => $moved->uid])->save();

    callApi($agency, 'GET', 'me', token: $token)
        ->assertOk()
        ->assertJsonPath('data.email', 'maria.new@example.com')
        ->assertJsonPath('data.email_verified', true)
        ->assertJsonPath('data.full_name', 'Maria Santos');
});

test('the account still shows while firebase is unreachable', function () {
    [$firebase, $agency, $identity, $customer, $token] = signedInMaria();
    $firebase->goOffline();

    callApi($agency, 'GET', 'me', token: $token)->assertOk()->assertJsonPath('data.email', 'maria@example.com');
});

test('editing details changes them here, renames the firebase user, and is audited', function () {
    [$firebase, $agency, $identity, $customer, $token] = signedInMaria();
    callApi($agency, 'PATCH', 'me', ['first_name' => 'Maria Clara', 'contact_number' => '09171234567', 'email' => 'other@example.com'], $token)
        ->assertOk()
        ->assertJsonPath('data.first_name', 'Maria Clara')
        ->assertJsonPath('data.contact_number', '09171234567')
        ->assertJsonPath('data.email', 'maria@example.com');

    expect($firebase->find($identity->uid)->displayName)->toBe('Maria Clara Santos')
        ->and(auditedAction($agency, AuditAction::UserProfileUpdated)?->changes)
        ->toBe(['first_name' => 'Maria Clara', 'contact_number' => '09171234567']);
});

test('changing the password changes it here and in firebase', function () {
    [$firebase, $agency, $identity, $customer, $token] = signedInMaria();
    callApi($agency, 'PUT', 'me/password', [
        'current_password' => 'current-password',
        'password' => 'a-new-password',
        'password_confirmation' => 'a-new-password',
    ], $token)->assertNoContent();

    expect(Hash::check('a-new-password', $customer->refresh()->password))->toBeTrue()
        ->and($firebase->passwordOf($identity->uid))->toBe('a-new-password')
        ->and(auditedAction($agency, AuditAction::AuthPasswordReset))->not->toBeNull();
});

test('the password does not change without the current one', function () {
    [$firebase, $agency, $identity, $customer, $token] = signedInMaria();
    callApi($agency, 'PUT', 'me/password', [
        'current_password' => 'wrong-password',
        'password' => 'a-new-password',
        'password_confirmation' => 'a-new-password',
    ], $token)->assertUnprocessable()->assertJsonValidationErrors('current_password');

    expect($firebase->passwordOf($identity->uid))->toBe('current-password')
        ->and(Hash::check('current-password', $customer->refresh()->password))->toBeTrue();
});

test('the password does not change while firebase is unreachable', function () {
    [$firebase, $agency, $identity, $customer, $token] = signedInMaria();
    $firebase->goOffline();

    callApi($agency, 'PUT', 'me/password', [
        'current_password' => 'current-password',
        'password' => 'a-new-password',
        'password_confirmation' => 'a-new-password',
    ], $token)->assertServiceUnavailable()->assertJsonPath('error.code', 'firebase_unavailable');

    expect(Hash::check('current-password', $customer->refresh()->password))->toBeTrue();
});

test('a forgotten password is answered the same whether or not the email has an account', function (string $email, array $sent) {
    [$firebase, $agency, $identity, $customer, $token] = signedInMaria();
    callApi($agency, 'POST', 'auth/forgot-password', ['email' => $email])->assertAccepted();

    expect($firebase->sentPasswordResets)->toBe($sent);
})->with([
    'an account' => ['maria@example.com', ['maria@example.com']],
    'no account' => ['nobody@example.com', []],
]);

test('a walk-in guest with no firebase user gets one, so the reset email can reach them', function () {
    [$firebase, $agency, $identity, $customer, $token] = signedInMaria();
    $guest = User::factory()->role(Role::Customer)->for($agency)->create(['email' => 'guest@example.com']);

    callApi($agency, 'POST', 'auth/forgot-password', ['email' => 'guest@example.com'])->assertAccepted();

    expect($guest->refresh()->firebase_uid)->toBe($firebase->findByEmail('guest@example.com')?->uid)->not->toBeNull()
        ->and($firebase->sentPasswordResets)->toBe(['guest@example.com']);
});

test('firebase sends the verification email again, only while the email is unverified', function () {
    [$firebase, $agency, $identity, $customer, $token] = signedInMaria();
    $customer->forceFill(['email_verified_at' => null])->save();
    $unverified = $firebase->addUser('juan@example.com', emailVerified: false);
    $juan = User::factory()->role(Role::Customer)->for($agency)->unverified()->firebase($unverified->uid)->create(['email' => 'juan@example.com']);
    $juanToken = $juan->createToken('iPhone', ['agency:'.$agency->id])->plainTextToken;

    callApi($agency, 'POST', 'me/email/verification-notification', token: $juanToken)->assertAccepted();
    callApi($agency, 'POST', 'me/email/verification-notification', token: $token)
        ->assertConflict()->assertJsonPath('error.code', 'email_already_verified');

    expect($firebase->sentEmailVerifications)->toBe(['juan@example.com']);
});

test('signing out ends only this device\'s token', function () {
    [$firebase, $agency, $identity, $customer, $token] = signedInMaria();
    $otherDevice = $customer->createToken('iPad', ['agency:'.$agency->id])->plainTextToken;

    callApi($agency, 'POST', 'auth/logout', token: $token)->assertNoContent();

    callApi($agency, 'GET', 'me', token: $token)->assertUnauthorized();
    callApi($agency, 'GET', 'me', token: $otherDevice)->assertOk();
    expect(auditedAction($agency, AuditAction::AuthLogout)?->context)->toBe(['scope' => 'device']);
});

test('deleting the account ends every token and deletes the firebase user', function () {
    [$firebase, $agency, $identity, $customer, $token] = signedInMaria();
    $customer->createToken('iPad', ['agency:'.$agency->id]);

    callApi($agency, 'DELETE', 'me', token: $token)->assertNoContent();

    expect($customer->refresh()->trashed())->toBeTrue()
        ->and(PersonalAccessToken::query()->where('tokenable_id', $customer->id)->exists())->toBeFalse()
        ->and($firebase->find($identity->uid))->toBeNull()
        ->and(auditedAction($agency, AuditAction::UserDeleted))->not->toBeNull();
});

test('the account is deleted even when firebase cannot be reached', function () {
    [$firebase, $agency, $identity, $customer, $token] = signedInMaria();
    $firebase->goOffline();

    callApi($agency, 'DELETE', 'me', token: $token)->assertNoContent();

    expect($customer->refresh()->trashed())->toBeTrue();
});

test('deleting the account ends a chat left open with the agency', function () {
    [, $agency, , $customer, $token] = signedInMaria();
    $chat = withinTenant($agency, fn () => ChatRequest::factory()->create(['customer_id' => $customer->id]));

    callApi($agency, 'DELETE', 'me', token: $token)->assertNoContent();

    expect(withinTenant($agency, fn () => $chat->refresh()))
        ->status->toBe(ChatRequestStatus::Closed)
        ->open_for_customer_id->toBeNull();
});
