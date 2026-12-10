<?php

use App\Enums\ChatRequestStatus;
use App\Enums\NotificationType;
use App\Enums\PlanFeature;
use App\Enums\PlanTier;
use App\Enums\Role;
use App\Events\ChatRequested;
use App\Models\ChatRequest;
use App\Models\Notification;
use App\Models\User;
use Illuminate\Database\UniqueConstraintViolationException;

/*
 * One open chat per customer is the schema's guarantee, not a lock's: SQLite,
 * where the suite runs, compiles lockForUpdate() to nothing (ROADMAP F1).
 */
test('the schema refuses a customer a second open chat, and allows a new one once it ends', function () {
    withinTenant(tenantOnDomain(), function (): void {
        $first = ChatRequest::factory()->create();

        expect(fn () => ChatRequest::factory()->create(['customer_id' => $first->customer_id]))
            ->toThrow(UniqueConstraintViolationException::class);

        $first->forceFill(['status' => ChatRequestStatus::Closed, 'open_for_customer_id' => null])->save();

        expect(ChatRequest::factory()->create(['customer_id' => $first->customer_id])->status)->toBe(ChatRequestStatus::Waiting);
    });
});

test('a chat gets a public id of its own, and its messages live under it in firestore', function () {
    withinTenant(tenantOnDomain(), function (): void {
        $chat = ChatRequest::factory()->create();

        expect($chat->public_id)->toBeUuid()
            ->and($chat->firestorePath())->toBe("chats/{$chat->public_id}")
            ->and($chat->refresh()->status)->toBe(ChatRequestStatus::Waiting);
    });
});

test('chat with customers starts on the advanced tier', function () {
    expect(PlanFeature::Chat->defaultTier())->toBe(PlanTier::Advanced);
});

test('a chat request tells every active member of staff, and nobody else', function () {
    $tenant = tenantOnDomain();
    $staff = collect([Role::Admin, Role::Manager, Role::Staff])->map(fn (Role $role) => User::factory()->role($role)->for($tenant)->create());
    User::factory()->role(Role::Staff)->for($tenant)->inactive()->create();
    $customer = User::factory()->role(Role::Customer)->for($tenant)->create(['first_name' => 'Maria', 'middle_name' => null, 'last_name' => 'Santos']);

    withinTenant($tenant, function () use ($customer, $staff): void {
        ChatRequested::dispatch(ChatRequest::factory()->create(['customer_id' => $customer->id, 'opening_message' => 'Is there a pickup from the pier?']));

        expect(Notification::query()->where('notification_type', NotificationType::ChatRequested)->pluck('user_id')->sort()->values()->all())
            ->toBe($staff->pluck('id')->sort()->values()->all())
            ->and(Notification::query()->value('message'))->toBe('Maria Santos wants to chat: “Is there a pickup from the pier?”');
    });
});
