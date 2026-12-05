<?php

use App\Enums\BookingQuestionType;
use App\Enums\Role;
use App\Models\Booking;
use App\Models\BookingAnswer;
use App\Models\BookingQuestion;
use App\Models\Option;
use App\Models\User;
use App\Services\Booking\BookingDraftLine;
use Illuminate\Validation\ValidationException;

use function Pest\Laravel\travelTo;

/**
 * A seat on a tour that asks, in order: a required passport number, an
 * optional diet, a required yes/no, a date, a number and a choice of size.
 * Call inside the agency.
 *
 * @return array{0: Option, 1: array<string, BookingQuestion>}
 */
function seatWithQuestions(): array
{
    $seat = seatOnTour();
    $ask = fn (int $sequence, string $label, BookingQuestionType $type, bool $required = false): BookingQuestion => BookingQuestion::factory()
        ->ofType($type)
        ->create(['item_id' => $seat->item_id, 'sequence' => $sequence, 'label' => $label, 'is_required' => $required]);

    return [$seat, [
        'passport' => $ask(1, 'Passport number', BookingQuestionType::ShortText, true),
        'diet' => $ask(2, 'Dietary needs', BookingQuestionType::LongText),
        'insured' => $ask(3, 'Travel insurance?', BookingQuestionType::YesNo, true),
        'birthday' => $ask(4, 'Date of birth', BookingQuestionType::Date),
        'luggage' => $ask(5, 'Checked bags', BookingQuestionType::Number),
        'size' => $ask(6, 'T-shirt size', BookingQuestionType::Choice),
    ]];
}

beforeEach(function () {
    travelTo('2026-11-03 10:00:00');
});

test('a booking keeps each answer on its line, with the question\'s wording and type, normalized; a blank optional answer keeps nothing', function () {
    $tenant = tenantOnDomain();
    $customer = User::factory()->role(Role::Customer)->for($tenant)->create();

    $answers = withinTenant($tenant, function () use ($customer): array {
        [$seat, $q] = seatWithQuestions();
        bookFor($customer, [new BookingDraftLine($seat->id, answers: [
            $q['passport']->id => ' P1234567A ', $q['diet']->id => '', $q['insured']->id => true,
            $q['birthday']->id => '1990-04-12', $q['luggage']->id => '2', $q['size']->id => 'Medium',
        ])]);

        return BookingAnswer::query()->orderBy('id')->get()
            ->map(fn (BookingAnswer $answer): array => [$answer->question_label, $answer->question_type, $answer->value, $answer->display()])->all();
    });

    expect($answers)->toBe([
        ['Passport number', BookingQuestionType::ShortText, 'P1234567A', 'P1234567A'],
        ['Travel insurance?', BookingQuestionType::YesNo, 'yes', 'Yes'],
        ['Date of birth', BookingQuestionType::Date, '1990-04-12', '1990-04-12'],
        ['Checked bags', BookingQuestionType::Number, '2', '2'],
        ['T-shirt size', BookingQuestionType::Choice, 'Medium', 'Medium'],
    ]);
});

test('a required question left unanswered, or an answer of the wrong kind, refuses the whole booking', function (string $question, mixed $answer, string $message) {
    $tenant = tenantOnDomain();
    $customer = User::factory()->role(Role::Customer)->for($tenant)->create();

    $outcome = withinTenant($tenant, function () use ($customer, $question, $answer): array {
        [$seat, $q] = seatWithQuestions();
        $answers = [$q['passport']->id => 'P1234567A', $q['insured']->id => 'no', $q[$question]->id => $answer];

        try {
            bookFor($customer, [new BookingDraftLine($seat->id, answers: $answers)]);
        } catch (ValidationException $invalid) {
            return [$invalid->errors(), Booking::query()->count(), BookingAnswer::query()->count(), "lines.0.answers.{$q[$question]->id}"];
        }

        return [[], Booking::query()->count(), BookingAnswer::query()->count(), ''];
    });

    expect($outcome[0][$outcome[3]] ?? null)->toBe([$message])
        ->and([$outcome[1], $outcome[2]])->toBe([0, 0]);
})->with([
    'no passport number' => ['passport', '', 'Answer this question.'],
    'yes/no left open' => ['insured', null, 'Answer this question.'],
    'yes/no answered maybe' => ['insured', 'maybe', 'Answer yes or no.'],
    'a date that is not one' => ['birthday', '12/04/1990', 'Give a date.'],
    'a number that is not one' => ['luggage', 'two', 'Give a number.'],
    'a size not on the list' => ['size', 'XXL', 'Choose one of the answers listed.'],
]);

test('an answer reads the same after its question is reworded', function () {
    $tenant = tenantOnDomain();
    $customer = User::factory()->role(Role::Customer)->for($tenant)->create();

    $label = withinTenant($tenant, function () use ($customer): string {
        [$seat, $q] = seatWithQuestions();
        bookFor($customer, [new BookingDraftLine($seat->id, answers: [$q['passport']->id => 'P1234567A', $q['insured']->id => 'no'])]);
        $q['passport']->update(['label' => 'Passport or national ID']);

        return BookingAnswer::query()->where('booking_question_id', $q['passport']->id)->sole()->question_label;
    });

    expect($label)->toBe('Passport number');
});
