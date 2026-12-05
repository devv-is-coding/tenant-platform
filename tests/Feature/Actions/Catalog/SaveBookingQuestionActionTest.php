<?php

use App\Actions\Catalog\SaveBookingQuestionAction;
use App\Enums\AuditAction;
use App\Enums\BookingQuestionType;
use App\Enums\PlanTier;
use App\Enums\Role;
use App\Models\AuditEvent;
use App\Models\BookingAnswer;
use App\Models\BookingQuestion;
use App\Models\Item;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Validation\ValidationException;

/**
 * Add a question to the listing as a new member of the agency's staff,
 * inside the agency.
 *
 * @param  array<string, mixed>  $input
 */
function addQuestion(Tenant $tenant, Item $item, array $input): BookingQuestion
{
    $staff = User::factory()->role(Role::Staff)->for($tenant)->create();

    return withinTenant($tenant, fn (): BookingQuestion => app(SaveBookingQuestionAction::class)->add($staff, $item, $input));
}

test('staff add a required choice question to a draft listing: its choices one per line, asked after the others, and audited', function () {
    $tenant = tenantOnDomain(tier: PlanTier::Basic);
    $tour = withinTenant($tenant, fn (): Item => Item::factory()->create(['name' => 'Japan Discovery']));
    withinTenant($tenant, fn (): BookingQuestion => BookingQuestion::factory()->for($tour)->create());

    $question = addQuestion($tenant, $tour, [
        'label' => ' T-shirt size ', 'question_type' => BookingQuestionType::Choice->value, 'is_required' => true,
        'choices' => "Small\n\n  Medium \nLarge\nSmall",
    ]);

    expect($question->only(['sequence', 'label', 'question_type', 'is_required', 'choices']))->toBe([
        'sequence' => 2, 'label' => 'T-shirt size', 'question_type' => BookingQuestionType::Choice, 'is_required' => true, 'choices' => ['Small', 'Medium', 'Large'],
    ])->and(withinTenant($tenant, fn (): array => AuditEvent::query()->where('action', AuditAction::ItemUpdated)->pluck('description')->all()))
        ->toBe(['Question "T-shirt size" added to Japan Discovery.']);
});

test('a question needs its wording, and a choice question at least two different choices', function (array $input, string $field, string $message) {
    $tenant = tenantOnDomain(tier: PlanTier::Basic);
    $tour = withinTenant($tenant, fn (): Item => Item::factory()->create());

    expect(fn () => addQuestion($tenant, $tour, ['label' => 'T-shirt size', 'question_type' => BookingQuestionType::Choice->value, 'is_required' => false, ...$input]))
        ->toThrow(fn (ValidationException $invalid) => expect($invalid->errors()[$field] ?? null)->toBe([$message]));

    expect(withinTenant($tenant, fn (): int => BookingQuestion::query()->count()))->toBe(0);
})->with([
    'no wording' => [['label' => '', 'choices' => "Small\nLarge"], 'label', 'The label field is required.'],
    'no choices' => [['choices' => ''], 'choices', 'List the choices, one per line.'],
    'one choice, twice' => [['choices' => "Small\nSmall"], 'choices', 'Give at least two different choices, one per line.'],
]);

test('a question that is not a choice keeps no choices', function () {
    $tenant = tenantOnDomain(tier: PlanTier::Basic);
    $tour = withinTenant($tenant, fn (): Item => Item::factory()->create());

    $question = addQuestion($tenant, $tour, ['label' => 'Passport number', 'question_type' => BookingQuestionType::ShortText->value, 'is_required' => true, 'choices' => "Small\nLarge"]);

    expect($question->choices)->toBeNull();
});

test('a listing asks at most twenty questions', function () {
    $tenant = tenantOnDomain(tier: PlanTier::Basic);
    $tour = withinTenant($tenant, fn (): Item => Item::factory()->create());
    withinTenant($tenant, fn () => BookingQuestion::factory()->for($tour)->count(SaveBookingQuestionAction::MAX_QUESTIONS)->sequence(fn ($sequence): array => ['sequence' => $sequence->index + 1])->create());

    expect(fn () => addQuestion($tenant, $tour, ['label' => 'One more', 'question_type' => BookingQuestionType::ShortText->value, 'is_required' => false]))
        ->toThrow(ValidationException::class, 'A listing asks at most 20 questions.');
});

test('questions follow their listing: a published one\'s cannot be changed, even by a manager', function () {
    $tenant = tenantOnDomain(tier: PlanTier::Basic);
    $manager = User::factory()->role(Role::Manager)->for($tenant)->create();
    $question = withinTenant($tenant, fn (): BookingQuestion => BookingQuestion::factory()->for(Item::factory()->published())->create(['label' => 'Before']));

    expect(fn () => withinTenant($tenant, fn (): BookingQuestion => app(SaveBookingQuestionAction::class)->update($manager, $question, ['label' => 'After', 'question_type' => BookingQuestionType::ShortText->value, 'is_required' => false])))
        ->toThrow(AuthorizationException::class);

    expect(withinTenant($tenant, fn (): ?string => $question->fresh()?->label))->toBe('Before');
});

test('removing a question keeps the answers already given, in the wording they were asked', function () {
    $tenant = tenantOnDomain(tier: PlanTier::Basic);
    $staff = User::factory()->role(Role::Staff)->for($tenant)->create();
    [$question, $answer] = withinTenant($tenant, function (): array {
        $question = BookingQuestion::factory()->create(['label' => 'Passport number']);

        return [$question, BookingAnswer::factory()->create(['booking_question_id' => $question->id, 'question_label' => 'Passport number', 'value' => 'P1234567A'])];
    });

    withinTenant($tenant, fn () => app(SaveBookingQuestionAction::class)->remove($staff, $question));

    expect(withinTenant($tenant, fn (): array => [
        BookingQuestion::query()->count(),
        BookingAnswer::query()->findOrFail($answer->id)->only(['question_label', 'value']),
    ]))->toBe([0, ['question_label' => 'Passport number', 'value' => 'P1234567A']]);
});
