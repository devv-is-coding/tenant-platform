<?php

namespace App\Models;

use App\Actions\Agency\UpdateAgencyBrandingAction;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Carbon;

/**
 * An agency's operating defaults and app branding: the one row in its own
 * `settings` table, created when the agency's database is provisioned. Read
 * it with `Settings::current()`.
 *
 * No CentralConnection: the model uses whichever tenant database tenancy has
 * made the default, so it must only be touched inside tenant context. The
 * agency's currency is not here; it lives only in `tenants.data`, read as
 * `tenant('currency')`.
 *
 * @property int $id
 * @property string $timezone
 * @property string $locale
 * @property int $booking_hold_minutes
 * @property int $deposit_percentage
 * @property string $default_check_in_time
 * @property string $default_check_out_time
 * @property bool $requires_listing_approval
 * @property string|null $app_display_name
 * @property string|null $brand_primary_color
 * @property string|null $brand_accent_color
 * @property string|null $logo_path
 * @property string|null $support_email
 * @property string|null $support_phone
 * @property string|null $messenger_url
 * @property string|null $office_address
 * @property string|null $opening_hours
 * @property int|null $opened_year
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property Carbon|null $deleted_at
 */
#[Fillable([
    'timezone',
    'locale',
    'booking_hold_minutes',
    'deposit_percentage',
    'default_check_in_time',
    'default_check_out_time',
    'requires_listing_approval',
    'app_display_name',
    'brand_primary_color',
    'brand_accent_color',
    'logo_path',
    'support_email',
    'support_phone',
    'messenger_url',
    'office_address',
    'opening_hours',
    'opened_year',
])]
class Settings extends Model
{
    use SoftDeletes;

    /**
     * The app's primary colour when the agency has not chosen one, or its
     * plan lacks the branded app: the platform's passport maroon (DESIGN.md).
     */
    public const DEFAULT_PRIMARY_COLOR = '#5B1626';

    /**
     * The app's accent colour by default: the platform's ink navy, its
     * primary action colour (DESIGN.md).
     */
    public const DEFAULT_ACCENT_COLOR = '#1D2B4F';

    /**
     * Get the current agency's settings row.
     */
    public static function current(): self
    {
        return static::query()->firstOrFail();
    }

    /**
     * Get today's date where the agency is, as Y-m-d. The app's own clock is
     * UTC, whose date can be a day behind or ahead.
     */
    public function today(): string
    {
        return today($this->timezone)->toDateString();
    }

    /**
     * Get the URL of the agency's logo, if it has one. Build it inside the
     * agency, like every agency file's URL (Media::urlFor()).
     */
    public function logoUrl(): ?string
    {
        return $this->logo_path === null ? null : Media::urlFor(UpdateAgencyBrandingAction::LOGO_DISK, $this->logo_path);
    }

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'booking_hold_minutes' => 'integer',
            'deposit_percentage' => 'integer',
            'requires_listing_approval' => 'boolean',
            'opened_year' => 'integer',
        ];
    }
}
