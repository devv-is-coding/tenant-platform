<?php

use App\Actions\Chat\AcceptChatAction;
use App\Actions\Chat\CancelChatAction;
use App\Actions\Chat\CloseChatAction;
use App\Actions\Chat\RequestChatAction;
use App\Enums\AuditAction;
use App\Enums\ChatRequestStatus;
use App\Enums\PlanTier;
use App\Enums\Role;
use App\Enums\TenantStatus;
use App\Events\ChatRequested;
use App\Exceptions\ApiException;
use App\Jobs\SyncChatHeader;
use App\Models\AuditEvent;
use App\Models\ChatRequest;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Event;
use Illuminate\Validation\ValidationException;

/**
 * An agency whose plan has chat, a customer of it with a complete profile,
 * and one member of staff, with Firebase faked and the header sync held back.
 *
 * @return array{Tenant, User, User}
 */
function chatAgency(TenantStatus $status = TenantStatus::Active): array
{
    fakeFirebase();
    Bus::fake([SyncChatHeader::class]);
    $agency = tenantOnDomain($status, PlanTier::Advanced);
    $customer = User::factory()->role(Role::Customer)->for($agency)->create(['contact_number' => '09171234567']);
    $staff = User::factory()->role(Role::Staff)->for($agency)->create();

    return [$agency, $customer, $staff];
}

test('a customer asks to chat: staff are told, and the header goes to firestore', function () {
    Event::fake([ChatRequested::class]);
    [$agency, $customer] = chatAgency();

    $chat = withinTenant($agency, fn () => app(RequestChatAction::class)->handle($customer, '  Is the pier pickup included?  '));

    expect($chat)
        ->status->toBe(ChatRequestStatus::Waiting)
        ->opening_message->toBe('Is the pier pickup included?')
        ->open_for_customer_id->toBe($customer->id)
        ->and($customer->refresh()->firebase_uid)->not->toBeNull();
    Event::assertDispatched(ChatRequested::class);
    Bus::assertDispatched(SyncChatHeader::class, fn (SyncChatHeader $job) => $job->chat->is($chat));
    expect(withinTenant($agency, fn () => AuditEvent::query()->where('action', AuditAction::ChatRequested)->exists()))->toBeTrue();
});

test('a customer without a contact number is asked to add one first', function () {
    [$agency, $customer] = chatAgency();
    $customer->forceFill(['contact_number' => null])->save();

    expect(fn () => withinTenant($agency, fn () => app(RequestChatAction::class)->handle($customer, 'Hello')))
        ->toThrow(function (ApiException $exception): void {
            expect($exception->errorCode)->toBe('profile_incomplete')->and($exception->extra)->toBe(['missing' => ['contact_number']]);
        });
});

test('a customer has one open chat at a time', function () {
    [$agency, $customer] = chatAgency();
    withinTenant($agency, fn () => app(RequestChatAction::class)->handle($customer, 'Hello'));

    withinTenant($agency, fn () => app(RequestChatAction::class)->handle($customer, 'Hello again'));
})->throws(ApiException::class, 'You already have a chat open with the agency.');

test('an agency whose plan lacks chat takes no requests', function () {
    fakeFirebase();
    $agency = tenantOnDomain(tier: PlanTier::Basic);
    $customer = User::factory()->role(Role::Customer)->for($agency)->create(['contact_number' => '09171234567']);

    withinTenant($agency, fn () => app(RequestChatAction::class)->handle($customer, 'Hello'));
})->throws(AuthorizationException::class);

test('a member of staff takes a waiting chat', function () {
    [$agency, $customer, $staff] = chatAgency();

    $chat = withinTenant($agency, function () use ($customer, $staff): ChatRequest {
        return app(AcceptChatAction::class)->handle($staff, ChatRequest::factory()->create(['customer_id' => $customer->id]));
    });

    expect($chat)->status->toBe(ChatRequestStatus::Active)->accepted_by->toBe($staff->id);
    Bus::assertDispatched(SyncChatHeader::class);
    expect(withinTenant($agency, fn () => AuditEvent::query()->where('action', AuditAction::ChatAccepted)->value('actor_id')))->toBe($staff->id);
});

test('when two take the same chat, the second is told someone else took it', function () {
    [$agency, $customer, $staff] = chatAgency();
    $colleague = User::factory()->role(Role::Staff)->for($agency)->create();

    withinTenant($agency, function () use ($customer, $staff, $colleague): void {
        $chat = ChatRequest::factory()->create(['customer_id' => $customer->id]);
        $sameChatLoadedEarlier = ChatRequest::query()->findOrFail($chat->id);
        app(AcceptChatAction::class)->handle($staff, $chat);

        expect(fn () => app(AcceptChatAction::class)->handle($colleague, $sameChatLoadedEarlier))
            ->toThrow(ValidationException::class, 'Someone else took this chat.')
            ->and($chat->refresh()->accepted_by)->toBe($staff->id);
    });
});

test('nobody outside the agency, and nobody while it is read-only, takes a chat', function (Closure $whoTakes, TenantStatus $status) {
    [$agency, $customer] = chatAgency($status);
    $taker = $whoTakes($agency);

    withinTenant($agency, fn () => app(AcceptChatAction::class)->handle($taker, ChatRequest::factory()->create(['customer_id' => $customer->id])));
})->with([
    'another agency\'s staff' => [fn () => User::factory()->role(Role::Staff)->for(tenantOnDomain())->create(), TenantStatus::Active],
    'its own staff while paused' => [fn (Tenant $agency) => User::factory()->role(Role::Staff)->for($agency)->create(), TenantStatus::Paused],
])->throws(AuthorizationException::class);

test('closing a chat frees the customer to ask again', function () {
    [$agency, $customer, $staff] = chatAgency();

    withinTenant($agency, function () use ($customer, $staff): void {
        $chat = ChatRequest::factory()->acceptedBy($staff)->create(['customer_id' => $customer->id]);

        $closed = app(CloseChatAction::class)->handle($staff, $chat);

        expect($closed)->status->toBe(ChatRequestStatus::Closed)->open_for_customer_id->toBeNull()->closed_by->toBe($staff->id)
            ->and(app(RequestChatAction::class)->handle($customer, 'One more thing')->status)->toBe(ChatRequestStatus::Waiting);
    });
});

test('a customer cannot close someone else\'s chat', function () {
    [$agency, $customer] = chatAgency();
    $otherCustomer = User::factory()->role(Role::Customer)->for($agency)->create();

    withinTenant($agency, fn () => app(CloseChatAction::class)->handle($otherCustomer, ChatRequest::factory()->create(['customer_id' => $customer->id])));
})->throws(AuthorizationException::class);

test('a customer withdraws a request nobody has taken, but not one someone has', function () {
    [$agency, $customer, $staff] = chatAgency();

    withinTenant($agency, function () use ($customer, $staff): void {
        $waiting = ChatRequest::factory()->create(['customer_id' => $customer->id]);
        expect(app(CancelChatAction::class)->handle($customer, $waiting))->status->toBe(ChatRequestStatus::Cancelled)->open_for_customer_id->toBeNull();

        $taken = ChatRequest::factory()->acceptedBy($staff)->create(['customer_id' => $customer->id]);
        expect(fn () => app(CancelChatAction::class)->handle($customer, $taken))->toThrow(AuthorizationException::class);
    });
});
