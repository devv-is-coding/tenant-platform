<?php

namespace Database\Seeders\Demo;

use Illuminate\Database\Seeder;

/**
 * Fills the platform with three demo agencies, ready to show: the super
 * admin, the plans, the agencies with their people and catalogs, and their
 * bookings. For a showcase on live, where the local DatabaseSeeder must never
 * run (it needs Faker, and its password is "password").
 *
 *     php artisan db:seed --class="Database\Seeders\Demo\DemoSeeder" --force
 *
 * Nothing is overwritten and nothing is made twice: every seeder skips what
 * is there, so a run that stopped halfway is finished by running it again. To
 * start over from an empty database, use `demo:reset`.
 *
 * Model events stay on: creating an agency is what sets up its database.
 */
class DemoSeeder extends Seeder
{
    public function run(): void
    {
        DemoAgencies::ensureReady();

        // Setting up an agency's database is queued. Run it at once instead:
        // the next seeder needs that database, and no worker may be running.
        $queue = config('queue.default');
        config(['queue.default' => 'sync']);

        try {
            $this->call([
                SuperAdminSeeder::class,
                SubscriptionPlanSeeder::class,
                TenantSeeder::class,
                TenantEmployeeSeeder::class,
                TenantCustomerSeeder::class,
                TourSeeder::class,
                VisaAssistanceSeeder::class,
                HotelSeeder::class,
                BookingSeeder::class,
            ]);
        } finally {
            config(['queue.default' => $queue]);
        }
    }
}
