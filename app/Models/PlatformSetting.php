<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Carbon;
use Stancl\Tenancy\Database\Concerns\CentralConnection;

/**
 * One setting the super admin chooses for the whole platform. A key with no
 * row has its default in code; see the migration.
 *
 * @property int $id
 * @property string $key
 * @property string|null $value
 * @property int|null $updated_by
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property Carbon|null $deleted_at
 */
#[Fillable([
    'key',
    'value',
    'updated_by',
])]
class PlatformSetting extends Model
{
    /**
     * The table lives in the central database, so the model must stay on the
     * central connection even when an agency's request reads it.
     */
    use CentralConnection, SoftDeletes;

    /**
     * Get the setting's value, or null when it was never set.
     */
    public static function valueOf(string $key): ?string
    {
        return self::query()->where('key', $key)->value('value');
    }

    /**
     * Set the setting, reusing its row even when it was soft-deleted.
     */
    public static function put(string $key, ?string $value, ?User $actor = null): self
    {
        $setting = self::withTrashed()->firstOrNew(['key' => $key]);
        $setting->fill(['value' => $value, 'updated_by' => $actor?->id]);
        $setting->deleted_at = null;
        $setting->save();

        return $setting;
    }
}
