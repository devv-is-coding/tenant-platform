<?php

use App\Models\Tenant;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\PendingCommand;

use function Pest\Laravel\artisan;
use function Pest\Laravel\assertModelExists;

/*
| Only what stops a reset is tested here. The reset itself empties the central
| database, which would pull it from under RefreshDatabase's transaction; the
| data it leaves behind is DemoSeederTest's subject.
*/

beforeEach(function () {
    useDemoSignIns();
});

/**
 * Run the reset, confirming it with the given name.
 */
function resetDemo(?string $confirm = null): PendingCommand
{
    $command = artisan('demo:reset', $confirm === null ? [] : ['--confirm' => $confirm]);

    return $command instanceof PendingCommand ? $command : throw new LogicException('The console is not mocked.');
}

test('without a confirmation the reset only says what it would delete', function () {
    $tenant = tenantOnDomain();

    resetDemo()
        ->expectsOutputToContain((string) $tenant->database()->getName())
        ->expectsOutputToContain('Nothing was changed.')
        ->assertSuccessful();

    assertModelExists($tenant);
    expect($tenant->database()->manager()->databaseExists((string) $tenant->database()->getName()))->toBeTrue();
});

test('the reset is refused when the confirmation names another database', function () {
    $tenant = tenantOnDomain();

    resetDemo('some_other_database')
        ->expectsOutputToContain('Nothing was changed.')
        ->assertFailed();

    assertModelExists($tenant);
});

test('a confirmed reset is refused while a sign-in has no password set', function () {
    $tenant = tenantOnDomain();
    config(['demo.passwords.customer' => null]);

    resetDemo(DB::connection()->getDatabaseName())
        ->expectsOutputToContain('DEMO_CUSTOMER_PASSWORD is not set')
        ->assertFailed();

    assertModelExists($tenant);
});

test('a confirmed reset is refused when a demo agency\'s database is there but no agency owns it', function () {
    $tenant = tenantOnDomain();
    $stray = new Tenant(['id' => 'bayawan']);
    $stray->database()->manager()->createDatabase($stray);

    try {
        resetDemo(DB::connection()->getDatabaseName())
            ->expectsOutputToContain('exists that no agency here owns')
            ->assertFailed();

        assertModelExists($tenant);
    } finally {
        ensureAgencyDatabaseIsGone($stray);
    }
});
