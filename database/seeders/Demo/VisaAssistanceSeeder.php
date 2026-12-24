<?php

namespace Database\Seeders\Demo;

use App\Enums\AvailabilityMode;
use App\Enums\ItemType;
use App\Models\Item;
use App\Models\Tenant;
use App\Models\User;

/**
 * Puts each agency's ten visa services on sale, with no picture: a visa needs
 * none. Each comes as the standard service and one with document pick-up.
 */
class VisaAssistanceSeeder extends ListingSeeder
{
    /**
     * What collecting and returning the papers adds to the fee, in pesos.
     */
    private const PICK_UP_FEE = 600;

    public function run(): void
    {
        $visas = DemoAgencies::visas();

        $this->inEachDemoAgency(function (Tenant $tenant, array $agency) use ($visas): void {
            foreach (array_keys($agency['visas']) as $position => $country) {
                $visa = $visas[$country];
                $price = $agency['visas'][$country];

                $details = [
                    'name' => 'Tourist Visa Assistance for '.$visa['country'],
                    'description' => $this->describe($visa['description'], ['Embassy and visa centre fees', 'courier fees'], $agency['policies']['visa']),
                    'processing_days_min' => $visa['processing'][0],
                    'processing_days_max' => $visa['processing'][1],
                    'validity_days' => $visa['validity'],
                    'requirements' => implode("\n", $visa['requirements']),
                ];

                $this->publish($tenant, ItemType::Visa, $details, $position + 10, function (User $writer, Item $item) use ($price): void {
                    $this->sell($writer, $item, AvailabilityMode::Unlimited, 'Standard assistance', $price, 0);
                    $this->sell($writer, $item, AvailabilityMode::Unlimited, 'With document pick-up and return', (string) ((int) $price + self::PICK_UP_FEE), 0);
                });
            }
        });
    }
}
