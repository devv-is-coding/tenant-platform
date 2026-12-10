<?php

namespace App\Models;

use App\Enums\ChatRequestStatus;
use Database\Factories\ChatRequestFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;

/**
 * A customer asking to chat with the agency's staff (CP-16): the header of a
 * chat whose messages live in Firestore under `chats/{public_id}`.
 *
 * `customer_id`, `accepted_by` and `closed_by` are central users in another
 * database, so not foreign keys. `open_for_customer_id` repeats the customer
 * while the chat is open, so its unique index allows one open chat each.
 *
 * @property int $id
 * @property string $public_id
 * @property int $customer_id
 * @property int|null $open_for_customer_id
 * @property string $opening_message
 * @property ChatRequestStatus $status
 * @property int|null $accepted_by
 * @property Carbon|null $accepted_at
 * @property int|null $closed_by
 * @property Carbon|null $closed_at
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property Carbon|null $deleted_at
 * @property-read User|null $customer
 * @property-read User|null $acceptedBy
 */
#[Fillable([
    'customer_id',
    'open_for_customer_id',
    'opening_message',
    'status',
])]
class ChatRequest extends Model
{
    /** @use HasFactory<ChatRequestFactory> */
    use HasFactory, SoftDeletes;

    /**
     * Give every chat its public id as it is made.
     */
    protected static function booted(): void
    {
        static::creating(function (ChatRequest $chat): void {
            $chat->public_id ??= (string) Str::uuid();
        });
    }

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'customer_id' => 'integer',
            'open_for_customer_id' => 'integer',
            'status' => ChatRequestStatus::class,
            'accepted_by' => 'integer',
            'accepted_at' => 'datetime',
            'closed_by' => 'integer',
            'closed_at' => 'datetime',
        ];
    }

    /**
     * Get the customer who asked.
     *
     * @return BelongsTo<User, $this>
     */
    public function customer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'customer_id');
    }

    /**
     * Get the member of staff who took the chat.
     *
     * @return BelongsTo<User, $this>
     */
    public function acceptedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'accepted_by');
    }

    /**
     * Where the chat's messages live in Firestore.
     */
    public function firestorePath(): string
    {
        return "chats/{$this->public_id}";
    }

    /**
     * Scope the query to chats still waiting or under way.
     *
     * @param  Builder<ChatRequest>  $query
     */
    #[Scope]
    protected function open(Builder $query): void
    {
        $query->whereIn('status', [ChatRequestStatus::Waiting, ChatRequestStatus::Active]);
    }
}
