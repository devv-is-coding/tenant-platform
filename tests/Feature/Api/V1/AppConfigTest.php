<?php

use App\Actions\Subscriptions\MovePlanFeatureAction;
use App\Enums\PlanFeature;
use App\Enums\PlanTier;
use App\Enums\TenantStatus;
use App\Models\Settings;
use App\Models\Tenant;
use App\Models\User;

/**
 * Give the agency its own look and contacts.
 */
function brandAgency(Tenant $agency, string $name, string $primary, string $accent): void
{
    withinTenant($agency, fn () => Settings::current()->update([
        'app_display_name' => $name,
        'brand_primary_color' => $primary,
        'brand_accent_color' => $accent,
        'logo_path' => 'branding/logo.png',
        'support_email' => 'help@'.$agency->id.'.example',
        'support_phone' => '09171234567',
    ]));
}

test('the app reads the agency\'s look, contacts, currency, status and features without a token', function () {
    $agency = tenantOnDomain(tier: PlanTier::Basic);
    brandAgency($agency, 'Dumaguete Tours', '#0E7490', '#F59E0B');

    $config = callApi($agency, 'GET', 'app-config')
        ->assertOk()
        ->assertJsonPath('data.agency', ['name' => $agency->name, 'status' => 'active', 'read_only' => false, 'notice' => null, 'opened_year' => null])
        ->assertJsonPath('data.branding.display_name', 'Dumaguete Tours')
        ->assertJsonPath('data.branding.primary_color', '#0E7490')
        ->assertJsonPath('data.branding.accent_color', '#F59E0B')
        ->assertJsonPath('data.contacts', ['email' => 'help@'.$agency->id.'.example', 'phone' => '09171234567', 'messenger_url' => null, 'address' => null, 'opening_hours' => null])
        ->assertJsonPath('data.currency', 'PHP');

    expect($config->json('data.branding.logo_url'))->toStartWith("http://{$agency->id}.localhost/")->toEndWith('branding/logo.png')
        ->and($config->json('data.features'))->toContain(PlanFeature::BrandedApp->value, PlanFeature::Catalog->value)
        ->not->toContain(PlanFeature::StripePayments->value);
});

test('the app reads the contacts and the year opened the agency filled in, on any plan', function () {
    $agency = tenantOnDomain();
    withinTenant($agency, fn () => Settings::current()->update([
        'messenger_url' => 'https://m.me/dgte-travel',
        'office_address' => '12 Rizal Boulevard, Dumaguete',
        'opening_hours' => 'Mon to Sat, 8 AM to 6 PM',
        'opened_year' => 2004,
    ]));

    callApi($agency, 'GET', 'app-config')
        ->assertOk()
        ->assertJsonPath('data.agency.opened_year', 2004)
        ->assertJsonPath('data.contacts.messenger_url', 'https://m.me/dgte-travel')
        ->assertJsonPath('data.contacts.address', '12 Rizal Boulevard, Dumaguete')
        ->assertJsonPath('data.contacts.opening_hours', 'Mon to Sat, 8 AM to 6 PM');
});

test('each agency\'s app gets its own look, never another agency\'s', function () {
    $dumaguete = tenantOnDomain(tier: PlanTier::Basic);
    $tanjay = tenantOnDomain(tier: PlanTier::Basic);
    brandAgency($dumaguete, 'Dumaguete Tours', '#0E7490', '#F59E0B');
    brandAgency($tanjay, 'Tanjay Travel', '#166534', '#DC2626');

    $config = callApi($dumaguete, 'GET', 'app-config')
        ->assertJsonPath('data.branding.display_name', 'Dumaguete Tours')
        ->assertJsonPath('data.branding.primary_color', '#0E7490')
        ->assertJsonPath('data.contacts.email', 'help@'.$dumaguete->id.'.example');

    expect($config->json('data.branding.logo_url'))->toStartWith("http://{$dumaguete->id}.localhost/");
    callApi($tanjay, 'GET', 'app-config')->assertJsonPath('data.branding.display_name', 'Tanjay Travel');
});

test('a suspended agency\'s app is told it is read-only, and why', function () {
    $agency = tenantOnDomain(TenantStatus::Suspended, PlanTier::Basic);

    callApi($agency, 'GET', 'app-config')
        ->assertOk()
        ->assertJsonPath('data.agency.status', 'suspended')
        ->assertJsonPath('data.agency.read_only', true)
        ->assertJsonPath('data.agency.notice', TenantStatus::Suspended->readOnlyNotice());
});

test('a feature the super admin moves out of the agency\'s tier leaves its app at once, and the look falls back without the branded app', function () {
    $agency = tenantOnDomain(tier: PlanTier::Basic);
    brandAgency($agency, 'Dumaguete Tours', '#0E7490', '#F59E0B');
    callApi($agency, 'GET', 'app-config')->assertJsonPath('data.branding.display_name', 'Dumaguete Tours');

    app(MovePlanFeatureAction::class)->handle(User::factory()->superAdmin()->create(), PlanFeature::BrandedApp, [
        'minimum_tier' => PlanTier::Pro->value,
        'move_reason' => 'The branded app is a Pro perk now.',
    ]);

    $config = callApi($agency, 'GET', 'app-config')
        ->assertJsonPath('data.branding', [
            'display_name' => $agency->name,
            'logo_url' => null,
            'primary_color' => Settings::DEFAULT_PRIMARY_COLOR,
            'accent_color' => Settings::DEFAULT_ACCENT_COLOR,
        ])
        ->assertJsonPath('data.contacts.phone', '09171234567');

    expect($config->json('data.features'))->not->toContain(PlanFeature::BrandedApp->value)->toContain(PlanFeature::Catalog->value);
});

test('an agency with no plan gets no features and the platform\'s look, its saved branding kept', function () {
    $agency = tenantOnDomain();
    brandAgency($agency, 'Dumaguete Tours', '#0E7490', '#F59E0B');

    callApi($agency, 'GET', 'app-config')
        ->assertOk()
        ->assertJsonPath('data.features', [])
        ->assertJsonPath('data.branding.display_name', $agency->name)
        ->assertJsonPath('data.branding.primary_color', Settings::DEFAULT_PRIMARY_COLOR);

    expect(withinTenant($agency, fn () => Settings::current()->app_display_name))->toBe('Dumaguete Tours');
});

test('a colour the agency left empty is the platform\'s', function () {
    $agency = tenantOnDomain(tier: PlanTier::Basic);
    brandAgency($agency, 'Dumaguete Tours', '#0E7490', '#F59E0B');
    withinTenant($agency, fn () => Settings::current()->update(['brand_accent_color' => null, 'logo_path' => null]));

    callApi($agency, 'GET', 'app-config')
        ->assertJsonPath('data.branding.primary_color', '#0E7490')
        ->assertJsonPath('data.branding.accent_color', Settings::DEFAULT_ACCENT_COLOR)
        ->assertJsonPath('data.branding.logo_url', null);
});

test('an agency still being set up has no app-config yet', function () {
    callApi(agencyBeingSetUp(), 'GET', 'app-config')
        ->assertServiceUnavailable()
        ->assertJsonPath('error.code', 'unavailable');
});
