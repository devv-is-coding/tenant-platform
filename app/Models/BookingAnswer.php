<?php

namespace App\Models;

use App\Enums\BookingQuestionType;
use Database\Factories\BookingAnswerFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Carbon;

/**
 * The guest's answer to one of a listing's booking questions, on the booking
 * line for that listing (CP-10).
 *
 * The question's wording and type are copied in when the booking is made, so
 * the answer reads the same after the question is reworded or deleted. The
 * value is stored normalized by its type; display() reads it back.
 *
 * @property int $id
 * @property int $booking_line_id
 * @property int|null $booking_question_id
 * @property string $question_label
 * @property BookingQuestionType $question_type
 * @property string $value
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property Carbon|null $deleted_at
 * @property-read BookingLine|null $line
 */
#[Fillable([
    'booking_line_id',
    'booking_question_id',
    'question_label',
    'question_type',
    'value',
])]
class BookingAnswer extends Model
{
    /** @use HasFactory<BookingAnswerFactory> */
    use HasFactory, SoftDeletes;

    /**
     * Get the answer as it reads to a person: "Yes" rather than "yes".
     */
    public function display(): string
    {
        return $this->question_type->display($this->value);
    }

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'question_type' => BookingQuestionType::class,
        ];
    }

    /**
     * @return BelongsTo<BookingLine, $this>
     */
    public function line(): BelongsTo
    {
        return $this->belongsTo(BookingLine::class, 'booking_line_id');
    }
}
