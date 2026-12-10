<?php

use App\Exceptions\FirebaseEmailInUseException;
use App\Exceptions\FirebaseUnavailableException;
use App\Exceptions\InvalidFirebaseTokenException;
use App\Services\Firebase\FirebaseAccounts;
use App\Services\Firebase\KreaitFirebaseAccounts;
use GuzzleHttp\Psr7\Response;
use Kreait\Firebase\Auth\SignIn\FailedToSignIn;
use Kreait\Firebase\Auth\SignInResult;
use Kreait\Firebase\Auth\SignInWithEmailAndPassword;
use Kreait\Firebase\Auth\UserRecord;
use Kreait\Firebase\Contract\Auth;
use Kreait\Firebase\Exception\Auth\ApiConnectionFailed;
use Kreait\Firebase\Exception\Auth\EmailExists;
use Kreait\Firebase\Exception\Auth\FailedToVerifyToken;
use Kreait\Firebase\Exception\Auth\UserNotFound;
use Lcobucci\JWT\Token\DataSet;
use Lcobucci\JWT\UnencryptedToken;
use Mockery\MockInterface;

/**
 * The gateway over a mocked Firebase Admin SDK: each test pins how an SDK
 * answer or failure reaches the app.
 */
function gatewayOver(Auth $auth): KreaitFirebaseAccounts
{
    return new KreaitFirebaseAccounts(fn (): Auth => $auth);
}

function firebaseAuthMock(): Auth&MockInterface
{
    return Mockery::mock(Auth::class);
}

/**
 * @param  array<string, mixed>  $overrides
 */
function firebaseUserRecord(array $overrides = []): UserRecord
{
    return UserRecord::fromResponseData([
        'localId' => 'uid-1',
        'createdAt' => '1765000000000',
        'email' => 'maria@example.com',
        'emailVerified' => true,
        'displayName' => 'Maria Santos',
        'providerUserInfo' => [['rawId' => 'maria@example.com', 'providerId' => 'password']],
        ...$overrides,
    ]);
}

function rejectedSignIn(int $status, string $message): FailedToSignIn
{
    return FailedToSignIn::withActionAndResponse(
        SignInWithEmailAndPassword::fromValues('maria@example.com', 'wrong-password'),
        new Response($status, [], json_encode(['error' => ['message' => $message]])),
    );
}

test('the app boots without firebase credentials, building the sdk only on first use', function () {
    expect(app(FirebaseAccounts::class))->toBeInstanceOf(KreaitFirebaseAccounts::class);
});

test('a wrong email or password is no match rather than an error', function () {
    $auth = firebaseAuthMock();
    $auth->shouldReceive('signInWithEmailAndPassword')->andThrow(rejectedSignIn(400, 'INVALID_LOGIN_CREDENTIALS'));

    expect(gatewayOver($auth)->verifyPassword('maria@example.com', 'wrong-password'))->toBeNull();
});

test('a password check that cannot reach firebase says firebase is unavailable', function (FailedToSignIn $failure) {
    $auth = firebaseAuthMock();
    $auth->shouldReceive('signInWithEmailAndPassword')->andThrow($failure);

    gatewayOver($auth)->verifyPassword('maria@example.com', 'secret-password');
})->with([
    'no answer' => fn () => FailedToSignIn::fromPrevious(new RuntimeException('Connection timed out')),
    'server error' => fn () => rejectedSignIn(503, 'UNAVAILABLE'),
])->throws(FirebaseUnavailableException::class);

test('a matching password gives the firebase user, signed in by password', function () {
    $auth = firebaseAuthMock();
    $auth->shouldReceive('signInWithEmailAndPassword')->andReturn(SignInResult::fromData(['localId' => 'uid-1']));
    $auth->shouldReceive('getUser')->with('uid-1')->andReturn(firebaseUserRecord());

    $identity = gatewayOver($auth)->verifyPassword('maria@example.com', 'secret-password');

    expect($identity)
        ->uid->toBe('uid-1')
        ->email->toBe('maria@example.com')
        ->emailVerified->toBeTrue()
        ->provider->toBe('password')
        ->displayName->toBe('Maria Santos');
});

test('an id token that does not verify is refused', function () {
    $auth = firebaseAuthMock();
    $auth->shouldReceive('verifyIdToken')->andThrow(new FailedToVerifyToken('The token is expired'));

    gatewayOver($auth)->verifyIdToken('expired-token');
})->throws(InvalidFirebaseTokenException::class);

test('a verified id token gives its user, with the sign-in method the token names', function () {
    $token = Mockery::mock(UnencryptedToken::class);
    $token->shouldReceive('claims')->andReturn(new DataSet(['sub' => 'uid-1', 'firebase' => ['sign_in_provider' => 'google.com']], ''));
    $auth = firebaseAuthMock();
    $auth->shouldReceive('verifyIdToken')->with('id-token', true)->andReturn($token);
    $auth->shouldReceive('getUser')->with('uid-1')->andReturn(firebaseUserRecord(['disabled' => true]));

    expect(gatewayOver($auth)->verifyIdToken('id-token'))
        ->uid->toBe('uid-1')
        ->provider->toBe('google.com')
        ->disabled->toBeTrue();
});

test('a google id token firebase rejects is refused', function () {
    $auth = firebaseAuthMock();
    $auth->shouldReceive('signInWithIdpIdToken')->andThrow(rejectedSignIn(400, 'INVALID_IDP_RESPONSE'));

    gatewayOver($auth)->signInWithGoogleIdToken('forged-google-token');
})->throws(InvalidFirebaseTokenException::class);

test('looking up a user firebase does not have finds no one', function () {
    $auth = firebaseAuthMock();
    $auth->shouldReceive('getUserByEmail')->andThrow(new UserNotFound('No user'));
    $auth->shouldReceive('getUser')->andThrow(new UserNotFound('No user'));

    expect(gatewayOver($auth)->findByEmail('nobody@example.com'))->toBeNull()
        ->and(gatewayOver($auth)->find('uid-gone'))->toBeNull();
});

test('a lookup that cannot reach firebase says firebase is unavailable', function () {
    $auth = firebaseAuthMock();
    $auth->shouldReceive('getUserByEmail')->andThrow(new ApiConnectionFailed('Connection refused'));

    gatewayOver($auth)->findByEmail('maria@example.com');
})->throws(FirebaseUnavailableException::class);

test('creating a user whose email firebase already has is refused, leaving that user alone', function () {
    $auth = firebaseAuthMock();
    $auth->shouldReceive('createUser')->andThrow(new EmailExists('EMAIL_EXISTS'));

    gatewayOver($auth)->createUser('maria@example.com', 'secret-password', 'Maria Santos');
})->throws(FirebaseEmailInUseException::class);

test('a password reset for an email firebase does not have sends nothing', function () {
    $auth = firebaseAuthMock();
    $auth->shouldReceive('getUserByEmail')->andThrow(new UserNotFound('No user'));
    $auth->shouldNotReceive('sendPasswordResetLink');

    gatewayOver($auth)->sendPasswordReset('nobody@example.com');
});
