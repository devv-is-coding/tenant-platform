<?php

namespace Database\Seeders\Demo;

use App\Actions\Catalog\ListingApprovalAction;
use App\Actions\Catalog\SaveListingAction;
use App\Actions\Catalog\SaveOptionAction;
use App\Actions\Catalog\StoreItemMediaAction;
use App\Actions\Inventory\AddInventoryBatchAction;
use App\Enums\AvailabilityMode;
use App\Enums\InventoryBatchReason;
use App\Enums\ItemType;
use App\Enums\Role;
use App\Models\Item;
use App\Models\Tenant;
use App\Models\User;
use Closure;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;

/**
 * How the tour, visa and hotel seeders put a listing on sale: a staff member
 * writes it, adds its options, stock and photo, and sends it; a manager
 * approves and publishes it.
 */
abstract class ListingSeeder extends DemoAgencySeeder
{
    public function __construct(
        protected SaveListingAction $saveListing,
        protected SaveOptionAction $saveOption,
        protected AddInventoryBatchAction $addStock,
        protected StoreItemMediaAction $storeMedia,
        protected ListingApprovalAction $approval,
    ) {}

    /**
     * Write one listing and publish it, unless the agency already has one by
     * that name, even a deleted one. All of it or none, so a run that stops
     * halfway leaves no half-written listing to skip next time.
     *
     * @param  array<string, mixed>  $details  what the listing form asks for
     * @param  Closure(User, Item): void  $complete  adds what this type needs before it can be sent
     */
    protected function publish(Tenant $tenant, ItemType $type, array $details, int $position, Closure $complete): void
    {
        if (Item::withTrashed()->where('name', $details['name'])->exists()) {
            return;
        }

        $staff = $this->team($tenant, Role::Staff);
        $writer = $staff[$position % count($staff)];
        $manager = $this->team($tenant, Role::Manager)[0];
        $writtenAt = $this->daysFromToday(-self::LISTED_DAYS_AGO + $position, 9);

        DB::transaction(function () use ($type, $details, $complete, $writer, $manager, $writtenAt): void {
            $item = $this->as($writer, $writtenAt, function () use ($type, $details, $complete, $writer): Item {
                $item = $this->saveListing->create($writer, $type, $details);
                $complete($writer, $item);

                return $this->approval->submit($writer, $item);
            });

            $this->as($manager, $writtenAt->addHours(5), fn (): Item => $this->approval->approveAndPublish($manager, $item));
        });
    }

    /**
     * Add an option and, unless it is unlimited, its opening stock.
     *
     * @param  array<string, mixed>  $nights
     */
    protected function sell(User $writer, Item $item, AvailabilityMode $mode, string $name, string $price, int $units, array $nights = []): void
    {
        $option = $this->saveOption->create($writer, $item, [
            'name' => $name,
            'availability_mode' => $mode->value,
            'price' => $price,
            ...$nights,
        ]);

        if ($mode->consumesInventory()) {
            $this->addStock->handle($writer, $option, ['quantity' => $units, 'reason' => InventoryBatchReason::InitialStock->value]);
        }
    }

    /**
     * Upload a bundled photo to the listing's gallery and feature it.
     */
    protected function picture(Item $item, string $photo, string $description): void
    {
        // `test: true` lets a file from the disk stand in for an upload.
        $file = new UploadedFile(DemoAgencies::photoPath($photo), basename($photo), 'image/jpeg', test: true);

        $media = $this->storeMedia->handle($item, ['file' => $file]);
        $media->update(['description' => $description]);
        $media->markAsFeatured();
    }

    /**
     * Join a listing's description with what the form has no field for: what
     * is not included, and the agency's terms.
     *
     * @param  list<string>  $exclusions
     */
    protected function describe(string $description, array $exclusions, string $policy): string
    {
        return implode("\n\n", array_filter([
            $description,
            $exclusions === [] ? '' : 'Not included: '.implode(', ', array_map(lcfirst(...), $exclusions)).'.',
            'Good to know: '.$policy,
        ]));
    }
}
