<?php

use App\Actions\Chat\AcceptChatAction;
use App\Enums\ChatRequestStatus;
use App\Enums\PlanTier;
use App\Enums\Role;
use App\Jobs\SyncChatHeader;
use App\Models\ChatRequest;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Support\Facades\Bus;

/**
 * A customer with a complete profile, signed in to the app of an agency on
 * the given tier, and one member of its staff, with Firebase faked and the
 * header sync held back.
 *
 * @return array{Tenant, User, string, User}
 */
function chattingCustomer(PlanTier $tier = PlanTier::Advanced): array
{
    fakeFirebase();
    Bus::fake([SyncChatHeader::class]);
    $agency = tenantOnDomain(tier: $tier);
    $customer = User::factory()->role(Role::Customer)->for($agency)->create(['first_name' => 'Maria', 'contact_number' => '09171234567']);
    $staff = User::factory()->role(Role::Staff)->for($agency)->create(['first_name' => 'Jose', 'last_name' => 'Rizal']);
    $token = $customer->createToken('Pixel 8', ['agency:'.$agency->id])->plainTextToken;

    return [$agency, $customer, $token, $staff];
}

function staffAccepts(Tenant $agency, User $staff, string $publicId): void
{
    withinTenant($agency, fn () => app(AcceptChatAction::class)->handle($staff, ChatRequest::query()->where('public_id', $publicId)->firstOrFail()));
}

test('a customer asks to chat, sees it accepted, and closes it', function () {
    [$agency, , $token, $staff] = chattingCustomer();

    $id = callApi($agency, 'POST', 'chat-requests', ['message' => 'Is the pier pickup included?'], $token)
        ->assertCreated()
        ->assertJsonPath('data.status', 'waiting')
        ->assertJsonPath('data.opening_message', 'Is the pier pickup included?')
        ->assertJsonPath('data.accepted_by', null)
        ->json('data.id');
    expect(callApi($agency, 'GET', 'chat-requests/current', token: $token)->json('data.firestore_path'))->toBe("chats/{$id}");

    staffAccepts($agency, $staff, $id);

    callApi($agency, 'GET', 'chat-requests/current', token: $token)
        ->assertOk()
        ->assertJsonPath('data.id', $id)
        ->assertJsonPath('data.status', 'active')
        ->assertJsonPath('data.accepted_by', ['first_name' => 'Jose']);

    callApi($agency, 'POST', "chat-requests/{$id}/close", token: $token)
        ->assertOk()
        ->assertJsonPath('data.status', 'closed');
    callApi($agency, 'GET', 'chat-requests/current', token: $token)->assertOk()->assertExactJson(['data' => null]);
});

test('a customer cancels a chat nobody has accepted yet, but not one staff took', function () {
    [$agency, , $token, $staff] = chattingCustomer();
    $first = callApi($agency, 'POST', 'chat-requests', ['message' => 'Hello?'], $token)->json('data.id');

    callApi($agency, 'DELETE', "chat-requests/{$first}", token: $token)->assertOk()->assertJsonPath('data.status', 'cancelled');

    $second = callApi($agency, 'POST', 'chat-requests', ['message' => 'Hello again'], $token)->assertCreated()->json('data.id');
    staffAccepts($agency, $staff, $second);

    callApi($agency, 'DELETE', "chat-requests/{$second}", token: $token)->assertForbidden();
    expect(withinTenant($agency, fn () => ChatRequest::query()->where('public_id', $second)->value('status')))->toBe(ChatRequestStatus::Active);
});

test('a second chat is refused while one is open', function () {
    [$agency, , $token] = chattingCustomer();
    callApi($agency, 'POST', 'chat-requests', ['message' => 'Hello?'], $token)->assertCreated();

    callApi($agency, 'POST', 'chat-requests', ['message' => 'Anyone?'], $token)
        ->assertConflict()
        ->assertJsonPath('error.code', 'chat_already_open');
});

test('another customer\'s chat is not found', function () {
    [$agency, , $token] = chattingCustomer();
    $id = callApi($agency, 'POST', 'chat-requests', ['message' => 'Hello?'], $token)->json('data.id');
    $other = User::factory()->role(Role::Customer)->for($agency)->create();
    $otherToken = $other->createToken('iPhone', ['agency:'.$agency->id])->plainTextToken;

    callApi($agency, 'POST', "chat-requests/{$id}/close", token: $otherToken)->assertNotFound()->assertJsonPath('error.code', 'not_found');
    callApi($agency, 'DELETE', "chat-requests/{$id}", token: $otherToken)->assertNotFound();
    callApi($agency, 'GET', 'chat-requests/current', token: $otherToken)->assertExactJson(['data' => null]);
});

test('the opening message is required and at most 1000 characters', function (string $message) {
    [$agency, , $token] = chattingCustomer();

    callApi($agency, 'POST', 'chat-requests', ['message' => $message], $token)
        ->assertUnprocessable()
        ->assertJsonValidationErrors('message');
})->with([
    'empty' => '',
    'too long' => str_repeat('a', 1001),
]);

test('chatting needs a signed-in customer', function () {
    [$agency] = chattingCustomer();

    callApi($agency, 'GET', 'chat-requests/current')->assertUnauthorized();
    callApi($agency, 'POST', 'chat-requests', ['message' => 'Hello?'])->assertUnauthorized();
});

test('below advanced a customer cannot ask to chat, but can still see and close an open chat', function () {
    [$agency, $customer, $token] = chattingCustomer(PlanTier::Basic);
    $open = withinTenant($agency, fn () => ChatRequest::factory()->for($customer, 'customer')->create());

    callApi($agency, 'POST', 'chat-requests', ['message' => 'Hello?'], $token)
        ->assertForbidden()
        ->assertJsonPath('error.code', 'feature_not_in_plan');
    callApi($agency, 'GET', 'chat-requests/current', token: $token)->assertOk()->assertJsonPath('data.id', $open->public_id);
    callApi($agency, 'POST', "chat-requests/{$open->public_id}/close", token: $token)->assertOk()->assertJsonPath('data.status', 'closed');
});
