<?php

namespace Database\Factories;

use App\Enums\BookingQuestionType;
use App\Models\BookingQuestion;
use App\Models\Item;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<BookingQuestion>
 */
class BookingQuestionFactory extends Factory
{
    /**
     * An optional short-answer question, first on a new listing.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'item_id' => Item::factory(),
            'sequence' => 1,
            'label' => 'Any dietary needs?',
            'question_type' => BookingQuestionType::ShortText,
            'is_required' => false,
            'choices' => null,
        ];
    }

    /**
     * A question that must be answered.
     */
    public function required(): static
    {
        return $this->state(['is_required' => true]);
    }

    /**
     * A question of the given type; a choice question gets its choices.
     *
     * @param  list<string>  $choices
     */
    public function ofType(BookingQuestionType $type, array $choices = ['Small', 'Medium', 'Large']): static
    {
        return $this->state([
            'question_type' => $type,
            'choices' => $type === BookingQuestionType::Choice ? $choices : null,
        ]);
    }
}
