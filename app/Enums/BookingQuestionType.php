<?php

namespace App\Enums;

use App\Models\BookingQuestion;
use Illuminate\Validation\Rule;

/**
 * Backed by the `booking_questions.question_type` tinyint column, and copied
 * onto each answer (`booking_answers.question_type`).
 *
 * What kind of answer a listing's booking question takes (CP-10). The
 * capstone kept a free-text type and checked nothing; here the type decides
 * how the answer is asked and checked, and how it is stored: always as text,
 * normalized (a yes/no as "yes" or "no", a date as Y-m-d), so an answer reads
 * the same whatever later happens to its question.
 */
enum BookingQuestionType: int
{
    case ShortText = 1;
    case LongText = 2;
    case Number = 3;
    case YesNo = 4;
    case Date = 5;
    case Choice = 6;

    /**
     * Get the human-readable label for the type.
     */
    public function label(): string
    {
        return match ($this) {
            self::ShortText => __('Short answer'),
            self::LongText => __('Long answer'),
            self::Number => __('Number'),
            self::YesNo => __('Yes or no'),
            self::Date => __('Date'),
            self::Choice => __('One choice from a list'),
        };
    }

    /**
     * Get the rules an answer of this type must pass, besides being given
     * when the question is required.
     *
     * @return list<mixed>
     */
    public function answerRules(BookingQuestion $question): array
    {
        return match ($this) {
            self::ShortText => ['string', 'max:255'],
            self::LongText => ['string', 'max:2000'],
            self::Number => ['numeric', 'between:-999999999,999999999'],
            self::YesNo => [Rule::in(['yes', 'no', true, false, '1', '0', 1, 0])],
            self::Date => ['date_format:Y-m-d'],
            self::Choice => [Rule::in($question->choices ?? [])],
        };
    }

    /**
     * Get an answer, already checked, as it is stored.
     */
    public function normalize(mixed $answer): string
    {
        return match ($this) {
            self::YesNo => in_array($answer, ['yes', true, '1', 1], true) ? 'yes' : 'no',
            self::Number => (string) (0 + $answer),
            default => trim((string) $answer),
        };
    }

    /**
     * Get a stored answer as it reads to a person.
     */
    public function display(string $value): string
    {
        return match ($this) {
            self::YesNo => $value === 'yes' ? __('Yes') : __('No'),
            default => $value,
        };
    }
}
