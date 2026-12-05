<?php

namespace App\Services\Booking;

use App\Enums\BookingQuestionType;
use App\Models\BookingQuestion;
use Illuminate\Support\Arr;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

/**
 * Checks the guest's answers to a listing's booking questions (CP-10), the
 * one set of rules for every place that asks them: the desk's new-booking
 * wizard checks its step with rules(), and BookingService checks again with
 * check() as it writes the booking, then stores what check() returns.
 *
 * Answers come keyed by question id. A required question must be answered;
 * an optional one may be left blank, and then stores nothing. Answers to
 * questions the listing does not ask are ignored.
 */
class BookingAnswers
{
    /**
     * Get the rules for the answers, each keyed by the prefix and the
     * question's id, such as `answers.12`.
     *
     * @param  Collection<int, BookingQuestion>  $questions
     * @return array<string, list<mixed>>
     */
    public function rules(Collection $questions, string $prefix = 'answers'): array
    {
        return $questions->mapWithKeys(fn (BookingQuestion $question): array => [
            "{$prefix}.{$question->id}" => [$question->is_required ? 'required' : 'nullable', ...$question->question_type->answerRules($question)],
        ])->all();
    }

    /**
     * Get the messages for the answers' rules, written to sit under the
     * question they belong to.
     *
     * @param  Collection<int, BookingQuestion>  $questions
     * @return array<string, string>
     */
    public function messages(Collection $questions, string $prefix = 'answers'): array
    {
        return $questions->flatMap(function (BookingQuestion $question) use ($prefix): array {
            $key = "{$prefix}.{$question->id}";

            return [
                "{$key}.required" => __('Answer this question.'),
                "{$key}.string" => __('Answer in words.'),
                "{$key}.max" => __('Keep the answer to :max characters.'),
                "{$key}.numeric" => __('Give a number.'),
                "{$key}.between" => __('Give a smaller number.'),
                "{$key}.date_format" => __('Give a date.'),
                "{$key}.in" => $question->question_type === BookingQuestionType::YesNo
                    ? __('Answer yes or no.')
                    : __('Choose one of the answers listed.'),
            ];
        })->all();
    }

    /**
     * Check the answers, and get the rows to store: each answered question's
     * id, wording and type, and the answer normalized by its type.
     *
     * @param  Collection<int, BookingQuestion>  $questions
     * @param  array<int|string, mixed>  $answers  keyed by question id
     * @return list<array{booking_question_id: int, question_label: string, question_type: BookingQuestionType, value: string}>
     *
     * @throws ValidationException for an answer missing or of the wrong kind
     */
    public function check(Collection $questions, array $answers, string $prefix = 'answers'): array
    {
        $data = [];
        Arr::set($data, $prefix, $answers);

        Validator::make($data, $this->rules($questions, $prefix), $this->messages($questions, $prefix))->validate();

        return array_values($questions
            ->filter(fn (BookingQuestion $question): bool => ! $this->isBlank($answers[$question->id] ?? null))
            ->map(fn (BookingQuestion $question): array => [
                'booking_question_id' => $question->id,
                'question_label' => $question->label,
                'question_type' => $question->question_type,
                'value' => $question->question_type->normalize($answers[$question->id]),
            ])
            ->all());
    }

    private function isBlank(mixed $answer): bool
    {
        return $answer === null || (is_string($answer) && trim($answer) === '');
    }
}
