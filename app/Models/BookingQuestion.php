<?php

namespace App\Models;

use App\Enums\BookingQuestionType;
use Database\Factories\BookingQuestionFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Carbon;

/**
 * One question a listing asks the guest when they book it (CP-10): its
 * wording, its type, whether it must be answered, and for a choice question
 * its choices. Asked in `sequence` order.
 *
 * A deleted question is soft-deleted; answers already given keep their own
 * copy of its wording (BookingAnswer).
 *
 * @property int $id
 * @property int $item_id
 * @property int $sequence
 * @property string $label
 * @property BookingQuestionType $question_type
 * @property bool $is_required
 * @property list<string>|null $choices
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property Carbon|null $deleted_at
 * @property-read Item|null $item
 */
#[Fillable([
    'item_id',
    'sequence',
    'label',
    'question_type',
    'is_required',
    'choices',
])]
class BookingQuestion extends Model
{
    /** @use HasFactory<BookingQuestionFactory> */
    use HasFactory, SoftDeletes;

    /**
     * Get the sequence a new question on the listing takes: one past every
     * question it has had, deleted ones included.
     */
    public static function nextSequenceFor(Item $item): int
    {
        return (int) static::withTrashed()->where('item_id', $item->id)->max('sequence') + 1;
    }

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'sequence' => 'integer',
            'question_type' => BookingQuestionType::class,
            'is_required' => 'boolean',
            'choices' => 'array',
        ];
    }

    /**
     * @return BelongsTo<Item, $this>
     */
    public function item(): BelongsTo
    {
        return $this->belongsTo(Item::class);
    }
}
