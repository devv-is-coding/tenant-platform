<?php

namespace Database\Factories;

use App\Enums\BookingQuestionType;
use App\Models\BookingAnswer;
use App\Models\BookingLine;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<BookingAnswer>
 */
class BookingAnswerFactory extends Factory
{
    /**
     * A short answer, with no question still linked.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'booking_line_id' => BookingLine::factory(),
            'booking_question_id' => null,
            'question_label' => 'Any dietary needs?',
            'question_type' => BookingQuestionType::ShortText,
            'value' => 'Vegetarian',
        ];
    }
}
