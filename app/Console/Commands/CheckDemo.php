<?php

namespace App\Console\Commands;

use App\Services\Demo\DemoCheck;
use App\Services\Demo\DemoCredentials;
use Database\Seeders\Demo\DemoAgencies;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\File;

/**
 * Reports on the seeded demo agencies without changing anything. It prints no
 * password; `--write` puts them in a file, for the computer it runs on.
 */
#[Signature('demo:check {--write= : Also write the accounts and their passwords to this file, such as "DEMO_ACCOUNTS_AND_CREDENTIALS.md"}')]
#[Description('Check the demo agencies: counts, plans, sign-ins, photos and that nothing is orphaned or shared')]
class CheckDemo extends Command
{
    /**
     * Execute the console command.
     */
    public function handle(DemoCheck $check, DemoCredentials $credentials): int
    {
        $missing = DemoAgencies::missingSettings();

        if ($missing !== []) {
            $this->components->error('Set these first, so the sign-ins can be checked: '.implode(', ', $missing).'.');

            return self::FAILURE;
        }

        $findings = $check->run();
        $failed = count(array_filter($findings, fn (array $finding): bool => ! $finding['ok']));

        $this->table(['Where', 'What', 'Found', ''], array_map(
            fn (array $finding): array => [$finding['where'], $finding['what'], $finding['found'], $finding['ok'] ? 'ok' : 'WRONG'],
            $findings,
        ));

        if ($failed > 0) {
            $this->components->error("{$failed} of ".count($findings).' checks failed.');

            return self::FAILURE;
        }

        $this->components->info('All '.count($findings).' checks passed.');

        $path = $this->option('write');

        if (is_string($path) && $path !== '') {
            File::put($path, $credentials->toMarkdown());
            $this->components->info("The accounts are in [{$path}]. Keep it private.");
        }

        return self::SUCCESS;
    }
}
