<?php

use App\Enums\PlanTier;
use App\Models\Item;
use App\Models\Option;
use App\Models\Settings;

test('the assistant is given the published listings, contacts and booking rules, without a token', function () {
    $agency = tenantOnDomain(tier: PlanTier::Advanced);
    withinTenant($agency, function () {
        Settings::current()->update([
            'app_display_name' => 'Dumaguete Tours',
            'support_email' => 'help@example.com',
            'support_phone' => '09171234567',
            'deposit_percentage' => 30,
            'booking_hold_minutes' => 45,
        ]);
        $tour = Item::factory()->published()->create(['name' => 'Apo Island Hopping', 'description' => '<p>Snorkel   with turtles.</p>']);
        Option::factory()->for($tour)->create(['price_minor' => 159900]);
        Option::factory()->for($tour)->create(['price_minor' => 129900]);
        Option::factory()->for($tour)->create(['price_minor' => 50000, 'is_active' => false]);
        Option::factory()->for(Item::factory()->create(['name' => 'Draft Tour']))->create();
        Option::factory()->for(Item::factory()->published()->create(['name' => 'Retired Tour', 'is_active' => false]))->create();
    });

    $response = callApi($agency, 'GET', 'assistant/context')
        ->assertOk()
        ->assertJsonPath('data.agency', ['name' => 'Dumaguete Tours', 'contacts' => ['email' => 'help@example.com', 'phone' => '09171234567']])
        ->assertJsonPath('data.booking_rules', ['deposit_percentage' => 30, 'hold_minutes' => 45, 'needs_agency_approval' => true, 'cancellation_window' => null])
        ->assertJsonCount(1, 'data.listings')
        ->assertJsonPath('data.listings.0.name', 'Apo Island Hopping')
        ->assertJsonPath('data.listings.0.type', 'tour')
        ->assertJsonPath('data.listings.0.description', 'Snorkel with turtles.')
        ->assertJsonPath('data.listings.0.from_price.amount_minor', 129900)
        ->assertJsonPath('data.listings.0.from_price.currency', 'PHP');

    expect($response->json('data.listings.0.from_price.formatted'))->toContain('1,299.00')
        ->and($response->json('data.instructions'))->toContain('Dumaguete Tours')->toContain('Talk to an agent');
});

test('the assistant is told which model to use, changed without a release of the app', function () {
    $agency = tenantOnDomain(tier: PlanTier::Advanced);

    callApi($agency, 'GET', 'assistant/context')->assertOk()->assertJsonPath('data.model', 'gemini-3.5-flash-lite');

    config(['services.assistant.model' => 'gemini-next']);
    callApi($agency, 'GET', 'assistant/context')->assertOk()->assertJsonPath('data.model', 'gemini-next');
});

test('the assistant never sees another agency\'s listings', function () {
    $dumaguete = tenantOnDomain(tier: PlanTier::Advanced);
    $tanjay = tenantOnDomain(tier: PlanTier::Advanced);
    withinTenant($tanjay, fn () => Option::factory()->for(Item::factory()->published()->create(['name' => 'Tanjay River Cruise']))->create());

    callApi($dumaguete, 'GET', 'assistant/context')->assertOk()->assertJsonCount(0, 'data.listings');
});

test('the assistant context is refused below advanced', function () {
    $agency = tenantOnDomain(tier: PlanTier::Basic);

    callApi($agency, 'GET', 'assistant/context')
        ->assertForbidden()
        ->assertJsonPath('error.code', 'feature_not_in_plan');
});
