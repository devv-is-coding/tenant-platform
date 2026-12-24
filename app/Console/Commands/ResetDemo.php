<?php

namespace App\Console\Commands;

use App\Models\PlatformSetting;
use App\Models\Tenant;
use App\Services\Plans\PlanFeatureMatrix;
use Database\Seeders\Demo\DemoAgencies;
use Database\Seeders\Demo\DemoSeeder;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Database\Connection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Empties the platform and fills it with the three demo agencies
 * (DemoSeeder). Everything goes, for good: every agency with its database,
 * every account, booking and setting. Take a backup first.
 *
 * Run without `--confirm`, it only says what it would delete and checks that
 * it could finish. It then needs the central database's name typed back, so
 * it cannot run by accident or against a database other than the one meant:
 * the name is the guard here, as live has no prompt to answer and Laravel's
 * own `migrate:fresh` is switched off there.
 *
 * It touches only the central database the app is configured with, and the
 * databases of the agencies listed in it. Files on ImageKit, chats in
 * Firestore and Firebase users are outside it and stay.
 */
#[Signature('demo:reset {--confirm= : The central database\'s name, to go ahead}')]
#[Description('Delete everything and seed the three demo agencies; without --confirm, only say what would be deleted')]
class ResetDemo extends Command
{
    /**
     * Execute the console command.
     */
    public function handle(PlanFeatureMatrix $featureMatrix): int
    {
        $central = DB::connection(config()->string('tenancy.database.central_connection'));
        $database = $central->getDatabaseName();
        $agencies = $this->agencies($central);

        $this->describeTarget($central, $agencies);

        $problems = $this->problems($agencies);

        if ($problems !== []) {
            $this->components->error('Nothing was changed. Fix this first:');
            $this->components->bulletList($problems);

            return self::FAILURE;
        }

        if ($this->option('confirm') !== $database) {
            $this->components->warn("Nothing was changed. Take a backup, then run this to delete everything above and seed the demo: php artisan demo:reset --confirm={$database}");

            return $this->option('confirm') === null ? self::SUCCESS : self::FAILURE;
        }

        $settings = $central->getSchemaBuilder()->hasTable('platform_settings') ? PlatformSetting::query()->pluck('value', 'key')->all() : [];

        $this->components->task('Deleting the agencies\' databases', fn () => array_map($this->dropDatabaseOf(...), $agencies));
        $this->components->task('Emptying the central database', fn () => $central->getSchemaBuilder()->dropAllTables());
        $this->call('migrate', ['--force' => true]);

        foreach ($settings as $key => $value) {
            PlatformSetting::put((string) $key, $value);
        }

        // Kept by record id, and the ids start again from 1: a new user would
        // be shown an old one's cached menu.
        Cache::flush();
        $featureMatrix->forget();

        $this->call('db:seed', ['--class' => DemoSeeder::class, '--force' => true]);

        return $this->call('demo:check');
    }

    /**
     * Get every agency, closed and deleted ones too: none when a run that
     * stopped left the central database empty.
     *
     * @return list<Tenant>
     */
    private function agencies(Connection $central): array
    {
        $agencies = [];

        if ($central->getSchemaBuilder()->hasTable('tenants')) {
            // Iterated on the builder: the stancl base model's TenantCollection
            // is not generic, so a fetched collection would lose the Tenant type.
            Tenant::withTrashed()->each(function (Tenant $tenant) use (&$agencies): void {
                $agencies[] = $tenant;
            });
        }

        return $agencies;
    }

    /**
     * Say which server and database this is, and what is in it.
     *
     * @param  list<Tenant>  $agencies
     */
    private function describeTarget(Connection $central, array $agencies): void
    {
        $this->components->twoColumnDetail('Environment', (string) app()->environment());
        $this->components->twoColumnDetail('Address', config()->string('app.url'));
        $this->components->twoColumnDetail('Database server', (string) ($central->getConfig('host') ?? $central->getDriverName()));
        $this->components->twoColumnDetail('Central database', $central->getDatabaseName());

        foreach ($agencies as $agency) {
            $this->components->twoColumnDetail(
                'Agency to delete: '.($agency->domains()->pluck('domain')->implode(', ') ?: $agency->id),
                $agency->staff()->count().' team, '.$agency->customers()->count().' customers, database '.$agency->database()->getName(),
            );
        }
    }

    /**
     * Get what would stop the run halfway, once everything is deleted.
     *
     * @param  list<Tenant>  $agencies
     * @return list<string>
     */
    private function problems(array $agencies): array
    {
        $problems = [
            ...array_map(fn (string $variable): string => "{$variable} is not set.", DemoAgencies::missingSettings()),
            ...array_map(fn (string $photo): string => "The photo {$photo} is missing.", DemoAgencies::missingPhotos()),
        ];

        $owned = array_map(fn (Tenant $agency): string => (string) $agency->database()->getName(), $agencies);

        foreach (DemoAgencies::all() as $agency) {
            $database = (new Tenant(['id' => $agency['id']]))->database();
            $name = (string) $database->getName();

            if (! in_array($name, $owned, true) && $database->manager()->databaseExists($name)) {
                $problems[] = "A database called {$name} exists that no agency here owns, so it will not be deleted. Remove or rename it yourself.";
            }
        }

        return $problems === [] ? $this->databaseProblems() : $problems;
    }

    /**
     * Try making and deleting an empty agency database, since the server may
     * not allow it or may be at its limit.
     *
     * @return list<string>
     */
    private function databaseProblems(): array
    {
        $probe = new Tenant(['id' => 'demo-probe-'.bin2hex(random_bytes(3))]);

        try {
            $probe->database()->manager()->createDatabase($probe);
            $probe->database()->manager()->deleteDatabase($probe);
        } catch (Throwable $exception) {
            return ['The database server did not let a new agency database be made and deleted: '.$exception->getMessage()];
        }

        return [];
    }

    /**
     * Delete an agency's database, if a run that stopped has not already.
     */
    private function dropDatabaseOf(Tenant $agency): void
    {
        $manager = $agency->database()->manager();

        if ($manager->databaseExists((string) $agency->database()->getName())) {
            $manager->deleteDatabase($agency);
        }
    }
}
