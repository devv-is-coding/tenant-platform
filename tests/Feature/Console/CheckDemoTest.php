<?php

use Illuminate\Support\Facades\File;

use function Pest\Laravel\artisan;

test('the check fails on a platform without the demo, and writes no accounts file', function () {
    useDemoSignIns();
    $path = storage_path('framework/testing/demo-accounts.md');

    artisan('demo:check', ['--write' => $path])
        ->expectsOutputToContain('checks failed.')
        ->assertFailed();

    expect(File::exists($path))->toBeFalse();
});
