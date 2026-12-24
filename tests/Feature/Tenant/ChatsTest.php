<?php

use App\Actions\Chat\CloseChatAction;
use App\Enums\ChatRequestStatus;
use App\Enums\PlanTier;
use App\Enums\Role;
use App\Jobs\SyncChatHeader;
use App\Models\ChatRequest;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Support\Facades\Bus;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;

use function Pest\Laravel\actingAs;

/**
 * Open the agency's chat inbox as the user, from within the agency, with the
 * header sync held back.
 */
function chatInbox(Tenant $tenant, User $user): Testable
{
    Bus::fake([SyncChatHeader::class]);
    tenancy()->initialize($tenant);

    return Livewire::actingAs($user)->test('pages::tenant.chats');
}

/**
 * A customer of the agency with the given first and last name and no middle name.
 */
function chatCustomer(Tenant $tenant, string $name): User
{
    [$first, $last] = explode(' ', $name);

    return User::factory()->role(Role::Customer)->for($tenant)->create(['first_name' => $first, 'middle_name' => null, 'last_name' => $last]);
}

/**
 * A customer of the agency waiting to chat. Call inside the agency.
 */
function waitingChat(Tenant $tenant, string $name = 'Maria Santos', string $message = 'Is the pier pickup included?'): ChatRequest
{
    return ChatRequest::factory()->for(chatCustomer($tenant, $name), 'customer')->create(['opening_message' => $message]);
}

test('staff open the chat inbox on the agency\'s domain; customers are refused', function () {
    $tenant = tenantOnDomain(tier: PlanTier::Advanced);

    actingAs(User::factory()->role(Role::Staff)->for($tenant)->create())
        ->get("http://{$tenant->id}.localhost/chats")
        ->assertOk()
        ->assertSee('Chats');

    tenancy()->end();

    actingAs(User::factory()->role(Role::Customer)->for($tenant)->create())
        ->get("http://{$tenant->id}.localhost/chats")
        ->assertForbidden();
});

test('chats are listed under the waiting, mine and closed tabs, waiting first', function () {
    $tenant = tenantOnDomain(tier: PlanTier::Advanced);
    $staff = User::factory()->role(Role::Staff)->for($tenant)->create();
    $colleague = User::factory()->role(Role::Staff)->for($tenant)->create();
    tenancy()->initialize($tenant);
    waitingChat($tenant, 'Maria Santos', 'Is the pier pickup included?');
    waitingChat($tenant, 'Ana Reyes', 'Can I bring my dog?');
    ChatRequest::factory()->acceptedBy($staff)->for(chatCustomer($tenant, 'Jun Cruz'), 'customer')->create();
    ChatRequest::factory()->acceptedBy($colleague)->for(chatCustomer($tenant, 'Lea Tan'), 'customer')->create();
    ChatRequest::factory()->acceptedBy($staff)->closed()->for(chatCustomer($tenant, 'Rico Lim'), 'customer')->create();

    $inbox = chatInbox($tenant, $staff)
        ->assertSet('tab', 'waiting')
        ->assertSeeInOrder(['Waiting (2)', 'Mine (1)', 'Closed', 'Maria Santos', 'Is the pier pickup included?', 'Ana Reyes'])
        ->assertDontSee('Jun Cruz')
        ->assertDontSee('Rico Lim');

    $inbox->set('tab', 'mine')
        ->assertSee('Jun Cruz')
        ->assertDontSee('Maria Santos')
        ->assertDontSee('Lea Tan');

    $inbox->set('tab', 'closed')
        ->assertSee('Rico Lim')
        ->assertDontSee('Jun Cruz');
});

test('an unknown tab falls back to the waiting chats', function () {
    $tenant = tenantOnDomain(tier: PlanTier::Advanced);
    $staff = User::factory()->role(Role::Staff)->for($tenant)->create();
    tenancy()->initialize($tenant);
    waitingChat($tenant, 'Maria Santos');

    chatInbox($tenant, $staff)
        ->set('tab', 'everything')
        ->assertSet('tab', 'waiting')
        ->assertSee('Maria Santos');
});

test('accepting a waiting chat makes it mine', function () {
    $tenant = tenantOnDomain(tier: PlanTier::Advanced);
    $staff = User::factory()->role(Role::Staff)->for($tenant)->create();
    tenancy()->initialize($tenant);
    $chat = waitingChat($tenant);

    chatInbox($tenant, $staff)
        ->call('accept', $chat->public_id)
        ->assertHasNoErrors()
        ->assertSet('chat', $chat->public_id)
        ->assertSet('tab', 'mine')
        ->assertSeeInOrder(['Waiting (0)', 'Mine (1)', 'Maria Santos'])
        ->assertSee('accepted by you');

    expect($chat->fresh())
        ->status->toBe(ChatRequestStatus::Active)
        ->accepted_by->toBe($staff->id);
    Bus::assertDispatched(SyncChatHeader::class);
});

test('accepting a chat a colleague already took says so and refreshes the list', function () {
    $tenant = tenantOnDomain(tier: PlanTier::Advanced);
    $staff = User::factory()->role(Role::Staff)->for($tenant)->create();
    $colleague = User::factory()->role(Role::Staff)->for($tenant)->create();
    tenancy()->initialize($tenant);
    $chat = waitingChat($tenant);
    $inbox = chatInbox($tenant, $staff)->assertSee('Waiting (1)');
    $chat->update(['status' => ChatRequestStatus::Active]);
    $chat->forceFill(['accepted_by' => $colleague->id, 'accepted_at' => now()])->save();

    $inbox->call('accept', $chat->public_id)
        ->assertOk()
        ->assertHasErrors('chat')
        ->assertSee('This chat is no longer waiting.')
        ->assertSee('Waiting (0)');

    expect($chat->fresh()?->accepted_by)->toBe($colleague->id);
});

test('accepting a chat the customer withdrew says so', function () {
    $tenant = tenantOnDomain(tier: PlanTier::Advanced);
    $staff = User::factory()->role(Role::Staff)->for($tenant)->create();
    tenancy()->initialize($tenant);
    $chat = waitingChat($tenant);
    $inbox = chatInbox($tenant, $staff);
    $chat->update(['status' => ChatRequestStatus::Cancelled, 'open_for_customer_id' => null]);

    $inbox->call('accept', $chat->public_id)
        ->assertOk()
        ->assertSee('This chat is no longer waiting.');

    expect($chat->fresh()?->status)->toBe(ChatRequestStatus::Cancelled);
});

test('when two take a chat at once, the second is told someone else took it', function () {
    $tenant = tenantOnDomain(tier: PlanTier::Advanced);
    $staff = User::factory()->role(Role::Staff)->for($tenant)->create();
    $colleague = User::factory()->role(Role::Staff)->for($tenant)->create();
    tenancy()->initialize($tenant);
    $chat = waitingChat($tenant);
    $inbox = chatInbox($tenant, $staff);

    // The colleague's accept lands just after this one reads the chat as waiting.
    $raced = false;
    ChatRequest::retrieved(function (ChatRequest $read) use (&$raced, $colleague): void {
        if (! $raced && $read->status === ChatRequestStatus::Waiting) {
            $raced = true;
            ChatRequest::query()->whereKey($read->id)->update(['status' => ChatRequestStatus::Active, 'accepted_by' => $colleague->id, 'accepted_at' => now()]);
        }
    });

    $inbox->call('accept', $chat->public_id)
        ->assertHasErrors('chat')
        ->assertSee('Someone else took this chat.');

    expect($chat->fresh()?->accepted_by)->toBe($colleague->id);
});

test('the member of staff who took a chat ends it, and it moves to closed', function () {
    $tenant = tenantOnDomain(tier: PlanTier::Advanced);
    $staff = User::factory()->role(Role::Staff)->for($tenant)->create();
    tenancy()->initialize($tenant);
    $chat = ChatRequest::factory()->acceptedBy($staff)->for(chatCustomer($tenant, 'Maria Santos'), 'customer')->create();

    chatInbox($tenant, $staff)
        ->call('open', $chat->public_id)
        ->assertSee('data-test="close-chat"', false)
        ->call('close')
        ->assertHasNoErrors()
        ->assertSet('tab', 'closed')
        ->assertSeeInOrder(['Mine (0)', 'Closed', 'Maria Santos'])
        ->assertDontSee('data-test="close-chat"', false);

    expect($chat->fresh())
        ->status->toBe(ChatRequestStatus::Closed)
        ->closed_by->toBe($staff->id);
});

test('closing a chat the customer already ended shows it as ended, still ended by the customer', function () {
    config([
        'services.firebase.project_id' => 'demo-project',
        'services.firebase.web.api_key' => 'web-key',
        'services.firebase.web.auth_domain' => 'demo-project.firebaseapp.com',
        'services.firebase.web.app_id' => '1:123:web:abc',
    ]);
    $tenant = tenantOnDomain(tier: PlanTier::Advanced);
    $manager = User::factory()->role(Role::Manager)->for($tenant)->create();
    tenancy()->initialize($tenant);
    $customer = chatCustomer($tenant, 'Maria Santos');
    $chat = ChatRequest::factory()->acceptedBy($manager)->for($customer, 'customer')->create();
    $inbox = chatInbox($tenant, $manager)->call('open', $chat->public_id)->assertSee('data-test="close-chat"', false);
    app(CloseChatAction::class)->handle($customer, $chat);

    $inbox->call('close')
        ->assertOk()
        ->assertHasNoErrors()
        ->assertSet('tab', 'closed')
        ->assertDispatched('toast-show', fn (string $event, array $params): bool => $params['slots']['text'] === 'The customer ended this chat.')
        ->assertSee('data-test="chat-ended"', false)
        ->assertDontSee('data-test="close-chat"', false);

    expect($chat->fresh()?->closed_by)->toBe($customer->id);
});

test('when the customer ends the open chat, the page catches up and says the customer ended it', function () {
    config([
        'services.firebase.project_id' => 'demo-project',
        'services.firebase.web.api_key' => 'web-key',
        'services.firebase.web.auth_domain' => 'demo-project.firebaseapp.com',
        'services.firebase.web.app_id' => '1:123:web:abc',
    ]);
    $tenant = tenantOnDomain(tier: PlanTier::Advanced);
    $manager = User::factory()->role(Role::Manager)->for($tenant)->create();
    tenancy()->initialize($tenant);
    $customer = chatCustomer($tenant, 'Maria Santos');
    $chat = ChatRequest::factory()->acceptedBy($manager)->for($customer, 'customer')->create();
    $inbox = chatInbox($tenant, $manager)->set('tab', 'mine')->call('open', $chat->public_id);

    // Told too soon, while the chat is still open, nothing changes.
    $inbox->call('chatEnded')->assertSet('tab', 'mine')->assertNotDispatched('toast-show');

    app(CloseChatAction::class)->handle($customer, $chat);

    $inbox->call('chatEnded')
        ->assertSet('tab', 'closed')
        ->assertDispatched('toast-show')
        ->assertSee('data-test="chat-ended"', false)
        ->assertSeeInOrder(['Mine (0)', 'The customer ended this chat.']);
});

test('without the firebase web settings the pane says chat is not set up yet', function () {
    config(['services.firebase.web.api_key' => null]);
    $tenant = tenantOnDomain(tier: PlanTier::Advanced);
    $staff = User::factory()->role(Role::Staff)->for($tenant)->create();
    tenancy()->initialize($tenant);
    $chat = ChatRequest::factory()->acceptedBy($staff)->create();

    chatInbox($tenant, $staff)
        ->call('open', $chat->public_id)
        ->assertSee('Chat is not set up yet')
        ->assertDontSee('Type a reply…');
});

test('with the firebase web settings the one who took the chat can reply; a colleague only reads', function () {
    config([
        'services.firebase.project_id' => 'demo-project',
        'services.firebase.web.api_key' => 'web-key',
        'services.firebase.web.auth_domain' => 'demo-project.firebaseapp.com',
        'services.firebase.web.app_id' => '1:123:web:abc',
    ]);
    $tenant = tenantOnDomain(tier: PlanTier::Advanced);
    $staff = User::factory()->role(Role::Staff)->for($tenant)->create(['first_name' => 'Jose', 'middle_name' => null, 'last_name' => 'Rizal']);
    $colleague = User::factory()->role(Role::Staff)->for($tenant)->create();
    tenancy()->initialize($tenant);
    $chat = ChatRequest::factory()->acceptedBy($staff)->create();

    chatInbox($tenant, $staff)
        ->call('open', $chat->public_id)
        ->assertSee('Type a reply…')
        ->assertSee($chat->public_id);

    chatInbox($tenant, $colleague)
        ->call('open', $chat->public_id)
        ->assertDontSee('Type a reply…')
        ->assertSee('Only Jose Rizal can reply in this chat.');
});

test('below advanced new chats cannot be taken, but ended ones stay readable and an open one can be closed', function () {
    $tenant = tenantOnDomain(tier: PlanTier::Basic);
    $staff = User::factory()->role(Role::Staff)->for($tenant)->create();
    tenancy()->initialize($tenant);
    $waiting = waitingChat($tenant);
    $closed = ChatRequest::factory()->acceptedBy($staff)->closed()->create(['opening_message' => 'Thanks for the help last week']);
    $open = ChatRequest::factory()->acceptedBy($staff)->create();

    chatInbox($tenant, $staff)
        ->assertSee('You can read and end chats, but not take new ones.')
        ->call('open', $closed->public_id)
        ->assertSee('Thanks for the help last week')
        ->call('accept', $waiting->public_id)
        ->assertForbidden();

    chatInbox($tenant, $staff)
        ->call('open', $open->public_id)
        ->call('close')
        ->assertHasNoErrors();

    expect($waiting->fresh()?->status)->toBe(ChatRequestStatus::Waiting)
        ->and($open->fresh()?->status)->toBe(ChatRequestStatus::Closed);
});

test('an ended chat says so at the bottom of the pane, with no reply box', function () {
    config([
        'services.firebase.project_id' => 'demo-project',
        'services.firebase.web.api_key' => 'web-key',
        'services.firebase.web.auth_domain' => 'demo-project.firebaseapp.com',
        'services.firebase.web.app_id' => '1:123:web:abc',
    ]);
    $tenant = tenantOnDomain(tier: PlanTier::Advanced);
    $staff = User::factory()->role(Role::Staff)->for($tenant)->create();
    tenancy()->initialize($tenant);
    $chat = ChatRequest::factory()->acceptedBy($staff)->closed()->create();

    chatInbox($tenant, $staff)
        ->call('open', $chat->public_id)
        ->assertSee('data-test="chat-ended"', false)
        ->assertSee('This chat has ended.')
        ->assertDontSee('Type a reply…');
});
