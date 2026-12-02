<?php

namespace App\Models;

use App\Enums\CustomerTransferStatus;
use Database\Factories\CustomerTransferFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Carbon;
use Stancl\Tenancy\Database\Concerns\CentralConnection;

/**
 * A customer's request to move from the agency they belong to to another,
 * decided by the agency they are leaving (ReleaseCustomerTransferAction).
 *
 * @property int $id
 * @property int $user_id
 * @property int|null $pending_for_user_id
 * @property string $from_tenant_id
 * @property string $to_tenant_id
 * @property CustomerTransferStatus $status
 * @property Carbon $requested_at
 * @property int|null $decided_by
 * @property Carbon|null $decided_at
 * @property string|null $decline_reason
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property Carbon|null $deleted_at
 * @property-read User|null $customer
 * @property-read Tenant|null $fromTenant
 * @property-read Tenant|null $toTenant
 */
#[Fillable([
    'user_id',
    'pending_for_user_id',
    'from_tenant_id',
    'to_tenant_id',
    'status',
    'requested_at',
    'decided_by',
    'decided_at',
    'decline_reason',
])]
class CustomerTransfer extends Model
{
    /**
     * The table lives in the central database, so the model must stay on the
     * central connection even when read from inside tenant context.
     *
     * @use HasFactory<CustomerTransferFactory>
     */
    use CentralConnection, HasFactory, SoftDeletes;

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'status' => CustomerTransferStatus::class,
            'requested_at' => 'datetime',
            'decided_at' => 'datetime',
        ];
    }

    /**
     * Get the customer asking to move, even if their account was deleted since.
     *
     * @return BelongsTo<User, $this>
     */
    public function customer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id')->withTrashed();
    }

    /**
     * Get the agency the customer is leaving.
     *
     * @return BelongsTo<Tenant, $this>
     */
    public function fromTenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class, 'from_tenant_id')->withTrashed();
    }

    /**
     * Get the agency the customer asked to move to.
     *
     * @return BelongsTo<Tenant, $this>
     */
    public function toTenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class, 'to_tenant_id')->withTrashed();
    }
}
