<?php

use App\Enums\Role;
use App\Jobs\SyncChatHeader;
use App\Models\ChatRequest;
use App\Models\User;
use App\Services\Chat\FirestoreChats;
use App\Services\Firebase\GoogleAccessToken;
use Illuminate\Http\Client\Request;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\Http;

/**
 * A Firebase project to write to, signed in with a fixed access token: no
 * request may leave the test unfaked.
 */
function useFirestore(): void
{
    config(['services.firebase.project_id' => 'devv-travels']);

    $accessToken = Mockery::mock(GoogleAccessToken::class);
    $accessToken->shouldReceive('token')->andReturn('firestore-access-token');
    app()->instance(GoogleAccessToken::class, $accessToken);
}

test('a chat\'s header is written where its messages live, with who may read and post', function () {
    useFirestore();
    Http::fake(['firestore.googleapis.com/*' => Http::response(['name' => 'ok'])]);
    $tenant = tenantOnDomain();
    $staff = User::factory()->role(Role::Staff)->for($tenant)->create();
    $customer = User::factory()->role(Role::Customer)->for($tenant)->firebase('fb-maria')->create();

    $chat = withinTenant($tenant, function () use ($staff, $customer): ChatRequest {
        $chat = ChatRequest::factory()->acceptedBy($staff)->create(['customer_id' => $customer->id]);
        SyncChatHeader::dispatchSync($chat);

        return $chat;
    });

    Http::assertSent(fn (Request $request): bool => $request->method() === 'PATCH'
        && $request->url() === "https://firestore.googleapis.com/v1/projects/devv-travels/databases/(default)/documents/chats/{$chat->public_id}"
        && $request->hasHeader('Authorization', 'Bearer firestore-access-token')
        && $request['fields']['tenant'] === ['stringValue' => $tenant->id]
        && $request['fields']['customer_uid'] === ['stringValue' => 'fb-maria']
        && $request['fields']['staff_uid'] === ['stringValue' => "staff:{$staff->id}"]
        && $request['fields']['status'] === ['stringValue' => 'active']);
});

test('a chat nobody has taken has no member of staff in its header', function () {
    useFirestore();
    Http::fake(['firestore.googleapis.com/*' => Http::response(['name' => 'ok'])]);

    withinTenant(tenantOnDomain(), fn () => SyncChatHeader::dispatchSync(ChatRequest::factory()->create()));

    Http::assertSent(fn (Request $request): bool => $request['fields']['staff_uid'] === ['nullValue' => null]
        && $request['fields']['status'] === ['stringValue' => 'waiting']);
});

test('a firestore failure fails the job, so the queue tries again', function () {
    useFirestore();
    Http::fake(['firestore.googleapis.com/*' => Http::response(['error' => 'unavailable'], 503)]);

    withinTenant(tenantOnDomain(), fn () => (new SyncChatHeader(ChatRequest::factory()->create()))->handle(app(FirestoreChats::class)));
})->throws(RequestException::class);

test('without a firebase project nothing is sent', function () {
    config(['services.firebase.project_id' => null]);
    Http::fake();

    withinTenant(tenantOnDomain(), fn () => SyncChatHeader::dispatchSync(ChatRequest::factory()->create()));

    Http::assertNothingSent();
});
