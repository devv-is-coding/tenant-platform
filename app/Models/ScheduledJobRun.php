<?php

namespace App\Models;

use App\Enums\ScheduledJob;
use App\Enums\ScheduledJobTrigger;
use Database\Factories\ScheduledJobRunFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Carbon;
use Stancl\Tenancy\Database\Concerns\CentralConnection;

/**
 * The latest run of one scheduled job; see the migration.
 *
 * @property int $id
 * @property ScheduledJob $command
 * @property ScheduledJobTrigger $trigger
 * @property int $exit_code
 * @property string|null $summary
 * @property Carbon $finished_at
 * @property int|null $ran_by
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property Carbon|null $deleted_at
 */
#[Fillable([
    'command',
    'trigger',
    'exit_code',
    'summary',
    'finished_at',
    'ran_by',
])]
class ScheduledJobRun extends Model
{
    /**
     * The table lives in the central database, so the model must stay on the
     * central connection even when a job runs inside an agency.
     *
     * @use HasFactory<ScheduledJobRunFactory>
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
            'command' => ScheduledJob::class,
            'trigger' => ScheduledJobTrigger::class,
            'exit_code' => 'integer',
            'finished_at' => 'datetime',
        ];
    }

    /**
     * Determine if the run finished without an error.
     */
    public function succeeded(): bool
    {
        return $this->exit_code === 0;
    }
}
