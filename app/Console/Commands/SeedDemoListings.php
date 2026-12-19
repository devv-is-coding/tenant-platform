<?php

namespace App\Console\Commands;

use App\Enums\PlanFeature;
use App\Enums\TenantStatus;
use App\Models\Tenant;
use Database\Seeders\CatalogSeeder;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

/**
 * Fills one agency's catalog for a showcase, on live too, where `db:seed`
 * must never run: it adds accounts whose password is "password", and needs
 * Faker, which production does not install. This adds listings only.
 */
#[Signature('demo:seed-listings {agency : The agency\'s id, such as "sibulan"}')]
#[Description('Add the demo tours, hotels and visas to one agency, published, skipping any it already has')]
class SeedDemoListings extends Command
{
    /**
     * Execute the console command.
     */
    public function handle(CatalogSeeder $catalog): int
    {
        $tenant = Tenant::query()->find($this->argument('agency'));

        if (! $tenant instanceof Tenant) {
            $this->components->error("No agency is called [{$this->argument('agency')}]. The agencies are: ".Tenant::query()->pluck('id')->implode(', ').'.');

            return self::FAILURE;
        }

        if ($tenant->status === TenantStatus::Provisioning) {
            $this->components->error("[{$tenant->id}] is still being set up, so it has no database yet.");

            return self::FAILURE;
        }

        ['added' => $added, 'skipped' => $skipped] = $catalog->addDemoListings($tenant);

        $this->components->bulletList($added);
        $this->components->info('Added '.count($added)." demo listing(s) to [{$tenant->id}]; skipped ".count($skipped).' it already had.');

        if (! $tenant->hasFeature(PlanFeature::Catalog)) {
            $this->components->warn("[{$tenant->id}] has no plan with the catalog, so its app shows no listings until a subscription starts.");
        }

        return self::SUCCESS;
    }
}
