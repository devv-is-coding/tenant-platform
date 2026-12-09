<?php

use App\Enums\AuditAction;
use App\Enums\Role;
use App\Models\AuditEvent;
use App\Models\PersonalAccessToken;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Support\Facades\Hash;
use Illuminate\Testing\TestResponse;

use function Pest\Laravel\json;

beforeEach(function () {
    $this->firebase = fakeFirebase();
    $this->agency = tenantOnDomain();
    $this->identity = $this->firebase->addUser('maria@example.com', 'current-password', displayName: 'Maria Santos');
    $this->customer = User::factory()->role(Role::Customer)->for($this->agency)->firebase($this->identity->uid)->create([
        'email' => 'maria@example.com',
        'password' => 'current-password',
        'first_name' => 'Maria',
        'middle_name' => null,
        'last_name' => 'Santos',
    ]);
    $this->token = $this->customer->createToken('Pixel 8', ['agency:'.$this->agency->id])->plainTextToken;
});

/**
 * Call the agency's API as its app does, with a bearer token (none for the
 * sign-in endpoints): tenancy and the guards reset, as at a request's start.
 *
 * @param  array<string, mixed>  $body
 */
function callApi(Tenant $tenant, string $method, string $path, array $body = [], ?string $token = null): TestResponse
{
    tenancy()->end();
    app('auth')->forgetGuards();

    return json($method, "http://{$tenant->id}.localhost/api/v1/{$path}", $body, $token === null ? [] : ['Authorization' => "Bearer {$token}"]);
}

function auditedAction(Tenant $tenant, AuditAction $action): ?AuditEvent
{
    tenancy()->initialize($tenant);

    return AuditEvent::query()->where('action', $action)->first();
}

test('the account shows a verification and an email change made in the app through firebase', function () {
    $this->customer->forceFill(['email_verified_at' => null])->save();
    $this->firebase->deleteUser($this->identity->uid);
    $moved = $this->firebase->addUser('maria.new@example.com');
    $this->customer->forceFill(['firebase_uid' => $moved->uid])->save();

    callApi($this->agency, 'GET', 'me', token: $this->token)
        ->assertOk()
        ->assertJsonPath('data.email', 'maria.new@example.com')
        ->assertJsonPath('data.email_verified', true)
        ->assertJsonPath('data.full_name', 'Maria Santos');
});

test('the account still shows while firebase is unreachable', function () {
    $this->firebase->goOffline();

    callApi($this->agency, 'GET', 'me', token: $this->token)->assertOk()->assertJsonPath('data.email', 'maria@example.com');
});

test('editing details changes them here, renames the firebase user, and is audited', function () {
    callApi($this->agency, 'PATCH', 'me', ['first_name' => 'Maria Clara', 'contact_number' => '09171234567', 'email' => 'other@example.com'], $this->token)
        ->assertOk()
        ->assertJsonPath('data.first_name', 'Maria Clara')
        ->assertJsonPath('data.contact_number', '09171234567')
        ->assertJsonPath('data.email', 'maria@example.com');

    expect($this->firebase->find($this->identity->uid)->displayName)->toBe('Maria Clara Santos')
        ->and(auditedAction($this->agency, AuditAction::UserProfileUpdated)?->changes)
        ->toBe(['first_name' => 'Maria Clara', 'contact_number' => '09171234567']);
});

test('changing the password changes it here and in firebase', function () {
    callApi($this->agency, 'PUT', 'me/password', [
        'current_password' => 'current-password',
        'password' => 'a-new-password',
        'password_confirmation' => 'a-new-password',
    ], $this->token)->assertNoContent();

    expect(Hash::check('a-new-password', $this->customer->refresh()->password))->toBeTrue()
        ->and($this->firebase->passwordOf($this->identity->uid))->toBe('a-new-password')
        ->and(auditedAction($this->agency, AuditAction::AuthPasswordReset))->not->toBeNull();
});

test('the password does not change without the current one', function () {
    callApi($this->agency, 'PUT', 'me/password', [
        'current_password' => 'wrong-password',
        'password' => 'a-new-password',
        'password_confirmation' => 'a-new-password',
    ], $this->token)->assertUnprocessable()->assertJsonValidationErrors('current_password');

    expect($this->firebase->passwordOf($this->identity->uid))->toBe('current-password')
        ->and(Hash::check('current-password', $this->customer->refresh()->password))->toBeTrue();
});

test('the password does not change while firebase is unreachable', function () {
    $this->firebase->goOffline();

    callApi($this->agency, 'PUT', 'me/password', [
        'current_password' => 'current-password',
        'password' => 'a-new-password',
        'password_confirmation' => 'a-new-password',
    ], $this->token)->assertServiceUnavailable()->assertJsonPath('error.code', 'firebase_unavailable');

    expect(Hash::check('current-password', $this->customer->refresh()->password))->toBeTrue();
});

test('a forgotten password is answered the same whether or not the email has an account', function (string $email, array $sent) {
    callApi($this->agency, 'POST', 'auth/forgot-password', ['email' => $email])->assertAccepted();

    expect($this->firebase->sentPasswordResets)->toBe($sent);
})->with([
    'an account' => ['maria@example.com', ['maria@example.com']],
    'no account' => ['nobody@example.com', []],
]);

test('a walk-in guest with no firebase user gets one, so the reset email can reach them', function () {
    $guest = User::factory()->role(Role::Customer)->for($this->agency)->create(['email' => 'guest@example.com']);

    callApi($this->agency, 'POST', 'auth/forgot-password', ['email' => 'guest@example.com'])->assertAccepted();

    expect($guest->refresh()->firebase_uid)->toBe($this->firebase->findByEmail('guest@example.com')?->uid)->not->toBeNull()
        ->and($this->firebase->sentPasswordResets)->toBe(['guest@example.com']);
});

test('firebase sends the verification email again, only while the email is unverified', function () {
    $this->customer->forceFill(['email_verified_at' => null])->save();
    $unverified = $this->firebase->addUser('juan@example.com', emailVerified: false);
    $juan = User::factory()->role(Role::Customer)->for($this->agency)->unverified()->firebase($unverified->uid)->create(['email' => 'juan@example.com']);
    $juanToken = $juan->createToken('iPhone', ['agency:'.$this->agency->id])->plainTextToken;

    callApi($this->agency, 'POST', 'me/email/verification-notification', token: $juanToken)->assertAccepted();
    callApi($this->agency, 'POST', 'me/email/verification-notification', token: $this->token)
        ->assertConflict()->assertJsonPath('error.code', 'email_already_verified');

    expect($this->firebase->sentEmailVerifications)->toBe(['juan@example.com']);
});

test('signing out ends only this device\'s token', function () {
    $otherDevice = $this->customer->createToken('iPad', ['agency:'.$this->agency->id])->plainTextToken;

    callApi($this->agency, 'POST', 'auth/logout', token: $this->token)->assertNoContent();

    callApi($this->agency, 'GET', 'me', token: $this->token)->assertUnauthorized();
    callApi($this->agency, 'GET', 'me', token: $otherDevice)->assertOk();
    expect(auditedAction($this->agency, AuditAction::AuthLogout)?->context)->toBe(['scope' => 'device']);
});

test('deleting the account ends every token and deletes the firebase user', function () {
    $this->customer->createToken('iPad', ['agency:'.$this->agency->id]);

    callApi($this->agency, 'DELETE', 'me', token: $this->token)->assertNoContent();

    expect($this->customer->refresh()->trashed())->toBeTrue()
        ->and(PersonalAccessToken::query()->where('tokenable_id', $this->customer->id)->exists())->toBeFalse()
        ->and($this->firebase->find($this->identity->uid))->toBeNull()
        ->and(auditedAction($this->agency, AuditAction::UserDeleted))->not->toBeNull();
});

test('the account is deleted even when firebase cannot be reached', function () {
    $this->firebase->goOffline();

    callApi($this->agency, 'DELETE', 'me', token: $this->token)->assertNoContent();

    expect($this->customer->refresh()->trashed())->toBeTrue();
});
