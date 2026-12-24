<?php

namespace App\Http\Resources\V1;

use App\Enums\PlanFeature;
use App\Models\Settings;
use App\Models\Tenant;
use Illuminate\Http\Request;

/**
 * What the agency's app reads as it opens (CU-2): how to look (name, logo,
 * colours), whom to contact, the currency, whether the agency is open for
 * business, and which features its plan includes, so the app hides the
 * screens it lacks.
 *
 * The branding falls back to the platform's defaults field by field when
 * the agency left one empty, and as a whole when its plan lacks the branded
 * app; what it saved is kept for when the plan includes it again. The
 * support contacts and the year it opened are not branding: they are shown
 * whenever they are set.
 *
 * Build it inside the agency: the settings come from its own database.
 *
 * @mixin Tenant
 */
class AppConfigResource extends ApiResource
{
    /**
     * Transform the resource into an array.
     *
     * @return array{agency: array{name: string, status: string, read_only: bool, notice: string|null, opened_year: int|null}, branding: array{display_name: string, logo_url: string|null, primary_color: string, accent_color: string}, contacts: array{email: string|null, phone: string|null, messenger_url: string|null, address: string|null, opening_hours: string|null}, currency: string, features: list<string>}
     */
    public function toArray(Request $request): array
    {
        $settings = Settings::current();
        $branded = $this->hasFeature(PlanFeature::BrandedApp);
        $name = (string) ($this->name ?? $this->id);

        return [
            'agency' => [
                'name' => $name,
                'status' => strtolower($this->status->name),
                'read_only' => $this->status->isReadOnly(),
                'notice' => $this->status->isReadOnly() ? $this->status->readOnlyNotice() : null,
                'opened_year' => $settings->opened_year,
            ],
            'branding' => [
                'display_name' => ($branded ? $settings->app_display_name : null) ?? $name,
                'logo_url' => $branded ? $settings->logoUrl() : null,
                'primary_color' => ($branded ? $settings->brand_primary_color : null) ?? Settings::DEFAULT_PRIMARY_COLOR,
                'accent_color' => ($branded ? $settings->brand_accent_color : null) ?? Settings::DEFAULT_ACCENT_COLOR,
            ],
            'contacts' => [
                'email' => $settings->support_email,
                'phone' => $settings->support_phone,
                'messenger_url' => $settings->messenger_url,
                'address' => $settings->office_address,
                'opening_hours' => $settings->opening_hours,
            ],
            'currency' => (string) $this->currency,
            'features' => array_map(fn (PlanFeature $feature): string => $feature->value, $this->features()),
        ];
    }
}
