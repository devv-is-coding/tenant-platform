<?php

namespace Database\Seeders;

use App\Concerns\RunsInTenant;
use App\Enums\AuditAction;
use App\Enums\AvailabilityMode;
use App\Enums\InventoryBatchReason;
use App\Enums\ItemStatus;
use App\Enums\ItemType;
use App\Enums\MediaType;
use App\Enums\Role;
use App\Models\Item;
use App\Models\Media;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Audit\AuditRecorder;
use Carbon\CarbonInterface;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use RuntimeException;

class CatalogSeeder extends Seeder
{
    use RunsInTenant;

    /**
     * Seed each tenant's catalog: items, their typed profiles, itinerary stops,
     * media and options, plus the opening inventory batch for every option that
     * tracks stock.
     *
     * Every agency gets a listing in each status, so each screen of the approval
     * flow has one to show: a draft still being written (its photo not yet
     * featured), one waiting for a decision, one approved but not yet on sale,
     * one sent back, and the ones on sale.
     *
     * Run TenantSeeder and UserSeeder first - items are attributed to a tenant's
     * seeded staff and manager.
     */
    public function run(): void
    {
        $this->runInEachTenant(function (Tenant $tenant): void {
            if (DB::table('items')->exists()) {
                return;
            }

            $staffId = User::query()->where('tenant_id', $tenant->id)->where('role', Role::Staff)->value('id');
            $managerId = User::query()->where('tenant_id', $tenant->id)->where('role', Role::Manager)->value('id');

            foreach ($this->catalog($tenant->id) as $item) {
                $this->seedItem($item, $staffId, $managerId);
            }
        });
    }

    /**
     * Add every demo listing on sale, from all the fixture agencies' catalogs,
     * to one real agency (`demo:seed-listings`). A listing whose slug the
     * agency already uses, even on a deleted one, is left alone, so a run that
     * stopped halfway can be run again.
     *
     * Unlike the fixtures, they get no invented history or author: each is
     * published now, by nobody, and the audit log says it is a demo listing.
     *
     * @return array{added: list<string>, skipped: list<string>} the listings' names
     */
    public function addDemoListings(Tenant $tenant): array
    {
        $listings = array_filter(
            [...$this->dumagueteCatalog(), ...$this->zamboanguitaCatalog(), ...$this->tanjayCatalog(), ...$this->dauinCatalog(), ...$this->bayawanCatalog()],
            fn (array $item): bool => $item['status'] === ItemStatus::Published,
        );

        return $this->runInTenant($tenant, function () use ($listings): array {
            $result = ['added' => [], 'skipped' => []];

            foreach ($listings as $item) {
                if (Item::withTrashed()->where('slug', $item['slug'])->exists()) {
                    $result['skipped'][] = $item['name'];

                    continue;
                }

                // Before the rows, so a photo that cannot be stored leaves no listing without it.
                foreach ($item['media'] as $file) {
                    if (! self::storePhoto($file['path'])) {
                        throw new RuntimeException("The photo [{$file['path']}] could not be stored.");
                    }
                }

                (new Item)->getConnection()->transaction(function () use ($item): void {
                    $now = now();
                    $itemId = $this->insertItem($this->departingLater($item), null, null, ['created' => $now, 'submitted' => $now, 'decided' => $now, 'published' => $now]);

                    app(AuditRecorder::class)->recordTenantEvent(
                        AuditAction::ItemPublished,
                        null,
                        __(':item added and published as a demo listing.', ['item' => $item['name']]),
                        subject: Item::query()->findOrFail($itemId),
                    );
                });

                $result['added'][] = $item['name'];
            }

            return $result;
        });
    }

    /**
     * Move a tour that has left, or leaves within two weeks, to at least
     * twelve weeks from now, its stops with it. Whole weeks, so it keeps its
     * days of the week.
     *
     * @param  array<string, mixed>  $item
     * @return array<string, mixed>
     */
    private function departingLater(array $item): array
    {
        if ($item['type'] !== ItemType::Tour) {
            return $item;
        }

        $departsOn = Date::parse($item['profile']['departs_on']);

        if ($departsOn->greaterThanOrEqualTo(today()->addWeeks(2))) {
            return $item;
        }

        $weeks = (int) ceil($departsOn->diffInDays(today()->addWeeks(12)) / 7);
        $later = fn (string $date): string => Date::parse($date)->addWeeks($weeks)->toDateString();

        $item['profile'] = [...$item['profile'], 'departs_on' => $later($item['profile']['departs_on']), 'returns_on' => $later($item['profile']['returns_on'])];
        $item['stops'] = array_map(
            fn (array $stop): array => [...$stop, 'starts_on' => $later($stop['starts_on']), 'ends_on' => $later($stop['ends_on'])],
            $item['stops'],
        );

        return $item;
    }

    /**
     * @param  array<string, mixed>  $item
     */
    private function seedItem(array $item, ?int $staffId, ?int $managerId): void
    {
        $now = now();
        $at = [
            'created' => $now->copy()->subDays(30),
            'submitted' => $now->copy()->subDays(20),
            'decided' => $now->copy()->subDays(15),
            'published' => $now->copy()->subDays(14),
        ];

        $itemId = $this->insertItem($item, $staffId, $managerId, $at);
        $this->seedAuditTrail($itemId, $item['status'], $staffId, $managerId, $at);
    }

    /**
     * Insert the listing with its profile, stops, gallery and options, as of
     * the given times. Returns its id.
     *
     * @param  array<string, mixed>  $item
     * @param  array{created: CarbonInterface, submitted: CarbonInterface, decided: CarbonInterface, published: CarbonInterface}  $at
     */
    private function insertItem(array $item, ?int $staffId, ?int $managerId, array $at): int
    {
        $status = $item['status'];
        $approved = in_array($status, [ItemStatus::Approved, ItemStatus::Published], true);

        $itemId = DB::table('items')->insertGetId([
            'item_type' => $item['type']->value,
            'name' => $item['name'],
            'slug' => $item['slug'],
            'description' => $item['description'],
            'item_status' => $status->value,
            'rejection_reason' => $status === ItemStatus::Rejected ? $item['rejection_reason'] : null,
            'submitted_at' => $status === ItemStatus::Draft ? null : $at['submitted'],
            'approved_at' => $approved ? $at['decided'] : null,
            'rejected_at' => $status === ItemStatus::Rejected ? $at['decided'] : null,
            'published_at' => $status === ItemStatus::Published ? $at['published'] : null,
            'created_by' => $staffId,
            'approved_by' => $approved || $status === ItemStatus::Rejected ? $managerId : null,
            'is_active' => true,
            'created_at' => $at['created'],
            'updated_at' => $this->lastChangedAt($status, $at),
        ]);

        $this->seedProfile($itemId, $item);

        if ($item['type'] === ItemType::Tour) {
            $this->seedItinerary($itemId, $item['stops']);
        }

        $this->seedMedia($itemId, $item['media']);
        $this->seedOptions($itemId, $item['options'], $staffId);

        return $itemId;
    }

    /**
     * When a listing in this status last changed: the last step of its history.
     *
     * @param  array{created: CarbonInterface, submitted: CarbonInterface, decided: CarbonInterface, published: CarbonInterface}  $at
     */
    private function lastChangedAt(ItemStatus $status, array $at): CarbonInterface
    {
        return match ($status) {
            ItemStatus::Draft => $at['created'],
            ItemStatus::Pending => $at['submitted'],
            ItemStatus::Approved, ItemStatus::Rejected => $at['decided'],
            ItemStatus::Published => $at['published'],
        };
    }

    /**
     * The listing's history up to its seeded status, as the listing page's
     * Record shows it: written by staff, then sent, then decided by the
     * manager, then (once approved) put on sale.
     *
     * @param  array{created: CarbonInterface, submitted: CarbonInterface, decided: CarbonInterface, published: CarbonInterface}  $at
     */
    private function seedAuditTrail(int $itemId, ItemStatus $status, ?int $staffId, ?int $managerId, array $at): void
    {
        $event = fn (AuditAction $action, ?int $actorId, Role $role, CarbonInterface $when, ?string $changes = null): array => [
            'actor_id' => $actorId,
            'actor_role' => $role->value,
            'action' => $action->value,
            'subject_type' => 'item',
            'subject_id' => $itemId,
            'changes' => $changes,
            'created_at' => $when,
        ];

        $rows = [$event(AuditAction::ItemCreated, $staffId, Role::Staff, $at['created'])];

        if ($status !== ItemStatus::Draft) {
            $rows[] = $event(AuditAction::ItemSubmitted, $staffId, Role::Staff, $at['submitted']);
        }

        if (in_array($status, [ItemStatus::Approved, ItemStatus::Published], true)) {
            $rows[] = $event(AuditAction::ItemApproved, $managerId, Role::Manager, $at['decided']);
        }

        if ($status === ItemStatus::Published) {
            $rows[] = $event(AuditAction::ItemPublished, $managerId, Role::Manager, $at['published']);
        }

        if ($status === ItemStatus::Rejected) {
            $rows[] = $event(AuditAction::ItemRejected, $managerId, Role::Manager, $at['decided'], (string) json_encode(
                ['item_status' => ['old' => ItemStatus::Pending->value, 'new' => ItemStatus::Rejected->value]],
            ));
        }

        DB::table('audit_events')->insert($rows);
    }

    /**
     * @param  array<string, mixed>  $item
     */
    private function seedProfile(int $itemId, array $item): void
    {
        $now = now();
        $profile = $item['profile'];
        $profile['item_id'] = $itemId;
        $profile['created_at'] = $now;
        $profile['updated_at'] = $now;

        if (isset($profile['inclusions'])) {
            $profile['inclusions'] = json_encode($profile['inclusions']);
        }

        if (isset($profile['requirements'])) {
            $profile['requirements'] = json_encode($profile['requirements']);
        }

        if (isset($profile['amenities'])) {
            $profile['amenities'] = json_encode($profile['amenities']);
        }

        DB::table($item['type']->profileTable())->insert($profile);
    }

    /**
     * @param  list<array{sequence: int, location: string, country_code: string, starts_on: string, ends_on: string, latitude: float, longitude: float}>  $stops
     */
    private function seedItinerary(int $itemId, array $stops): void
    {
        $now = now();

        DB::table('itinerary_stops')->insert(array_map(
            fn (array $stop): array => [
                ...$stop,
                'item_id' => $itemId,
                'created_at' => $now,
                'updated_at' => $now,
            ],
            $stops,
        ));
    }

    /**
     * Seed the listing's gallery, and put each photo on the agency's own disk
     * (UX-7): the demo's photos are bundled in database/seeders/photos, freely
     * licensed from Wikimedia Commons (credits.json names each one's author
     * and licence), so a seeded gallery shows real pictures.
     *
     * @param  list<array{path: string, file_name: string, featured: bool, description: string}>  $media
     */
    private function seedMedia(int $itemId, array $media): void
    {
        $now = now();

        $rows = [];

        foreach ($media as $sortOrder => $file) {
            self::storePhoto($file['path']);

            $rows[] = [
                'item_id' => $itemId,
                'disk' => Media::DISK,
                'path' => $file['path'],
                'file_name' => $file['file_name'],
                'description' => $file['description'],
                'media_type' => MediaType::Image->value,
                'mime_type' => 'image/jpeg',
                'featured_for_item_id' => $file['featured'] ? $itemId : null,
                'sort_order' => $sortOrder,
                'created_at' => $now,
                'updated_at' => $now,
            ];
        }

        DB::table('media')->insert($rows);
    }

    /**
     * Put one of the bundled demo photos on the current agency's media disk,
     * at the path the seeded gallery names, unless it is there already. Call
     * inside the agency. Returns whether the disk holds it now.
     */
    public static function storePhoto(string $path): bool
    {
        $disk = Storage::disk(Media::DISK);
        $bundled = database_path('seeders/photos/'.$path);

        if ($disk->exists($path)) {
            return true;
        }

        return is_file($bundled) && $disk->put($path, (string) file_get_contents($bundled));
    }

    /**
     * @param  non-empty-list<array{name: string, mode: AvailabilityMode, price_minor: int, min_nights?: int, max_nights?: int, batch_quantity?: int}>  $options
     */
    private function seedOptions(int $itemId, array $options, ?int $staffId): void
    {
        $now = now();

        foreach ($options as $option) {
            $optionId = DB::table('options')->insertGetId([
                'item_id' => $itemId,
                'name' => $option['name'],
                'availability_mode' => $option['mode']->value,
                'price_minor' => $option['price_minor'],
                'min_nights' => $option['min_nights'] ?? null,
                'max_nights' => $option['max_nights'] ?? null,
                'is_active' => true,
                'created_by' => $staffId,
                'created_at' => $now,
                'updated_at' => $now,
            ]);

            // Only options whose mode tracks stock carry a batch quantity;
            // Unlimited options (visas) have none and write no ledger rows.
            if (isset($option['batch_quantity'])) {
                DB::table('inventory_batches')->insert([
                    'option_id' => $optionId,
                    'quantity' => $option['batch_quantity'],
                    'reason' => InventoryBatchReason::InitialStock->value,
                    'notes' => 'Opening allocation',
                    'added_by' => $staffId,
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);
            }
        }

    }

    /**
     * @return list<array<string, mixed>>
     */
    private function catalog(string $tenantId): array
    {
        return match ($tenantId) {
            'dumaguete' => $this->dumagueteCatalog(),
            'tanjay' => $this->tanjayCatalog(),
            'dauin' => $this->dauinCatalog(),
            'bayawan' => $this->bayawanCatalog(),
            default => $this->zamboanguitaCatalog(),
        };
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function dumagueteCatalog(): array
    {
        return [
            [
                'type' => ItemType::Tour,
                'name' => 'Japan Discovery: Tokyo, Hokkaido & Okinawa',
                'slug' => 'japan-discovery',
                'description' => 'A 12-day loop through Tokyo, Hokkaido and Okinawa, with an English-speaking guide throughout.',
                'status' => ItemStatus::Published,
                'profile' => [
                    'max_adults' => 4,
                    'max_kids' => 2,
                    'baggage_allowance_kg' => 20,
                    'meeting_point' => 'NAIA Terminal 3, Manila',
                    'inclusions' => ['Return airfare', 'Hotel accommodation', 'Daily breakfast', 'English-speaking guide'],
                    'departs_on' => '2026-12-01',
                    'returns_on' => '2026-12-12',
                ],
                'stops' => [
                    ['sequence' => 1, 'location' => 'Tokyo', 'country_code' => 'JP', 'starts_on' => '2026-12-01', 'ends_on' => '2026-12-04', 'latitude' => 35.676200, 'longitude' => 139.650300],
                    ['sequence' => 2, 'location' => 'Hokkaido', 'country_code' => 'JP', 'starts_on' => '2026-12-05', 'ends_on' => '2026-12-08', 'latitude' => 43.061800, 'longitude' => 141.354500],
                    ['sequence' => 3, 'location' => 'Okinawa', 'country_code' => 'JP', 'starts_on' => '2026-12-09', 'ends_on' => '2026-12-12', 'latitude' => 26.212400, 'longitude' => 127.680900],
                ],
                'media' => [
                    ['path' => 'items/japan-discovery/tokyo-skyline.jpg', 'file_name' => 'tokyo-skyline.jpg', 'featured' => true, 'description' => 'Tokyo Tower lit up among the city\'s towers at night'],
                    ['path' => 'items/japan-discovery/okinawa-beach.jpg', 'file_name' => 'okinawa-beach.jpg', 'featured' => false, 'description' => 'White sand and turquoise water on an Okinawa beach'],
                ],
                'options' => [
                    ['name' => 'Solo', 'mode' => AvailabilityMode::Capacity, 'price_minor' => 49900, 'batch_quantity' => 20],
                    ['name' => 'Couple', 'mode' => AvailabilityMode::Capacity, 'price_minor' => 69900, 'batch_quantity' => 20],
                    ['name' => 'Family (5)', 'mode' => AvailabilityMode::Capacity, 'price_minor' => 99900, 'batch_quantity' => 10],
                ],
            ],
            [
                'type' => ItemType::Hotel,
                'name' => 'Hotel Palwa Dumaguete',
                'slug' => 'hotel-palwa',
                'description' => 'A boulevard-front hotel in Dumaguete City, five minutes from Silliman University.',
                'status' => ItemStatus::Published,
                'profile' => [
                    'max_adults' => 2,
                    'amenities' => ['Wi-Fi', 'Air conditioning', 'Hot shower', 'Breakfast included'],
                    'check_in_time' => '14:00:00',
                    'check_out_time' => '12:00:00',
                ],
                'stops' => [],
                'media' => [
                    ['path' => 'items/hotel-palwa/lobby.jpg', 'file_name' => 'lobby.jpg', 'featured' => true, 'description' => 'A bright hotel lobby with the reception desk and lounge chairs'],
                    ['path' => 'items/hotel-palwa/room-101.jpg', 'file_name' => 'room-101.jpg', 'featured' => false, 'description' => 'A double bed with white linen between two bedside lamps'],
                ],
                'options' => [
                    ['name' => 'Room 101', 'mode' => AvailabilityMode::Nightly, 'price_minor' => 19900, 'min_nights' => 1, 'max_nights' => 30, 'batch_quantity' => 2],
                    ['name' => 'Standard Double, 2 Queen Beds', 'mode' => AvailabilityMode::Nightly, 'price_minor' => 16000, 'min_nights' => 1, 'max_nights' => 30, 'batch_quantity' => 3],
                ],
            ],
            [
                'type' => ItemType::Visa,
                'name' => 'Japan Tourist e-Visa',
                'slug' => 'japan-evisa',
                'description' => 'Tourist e-visa processing for Japan, submitted through our accredited visa desk.',
                'status' => ItemStatus::Published,
                'profile' => [
                    'processing_days_min' => 5,
                    'processing_days_max' => 10,
                    'validity_days' => 90,
                    'requirements' => ['Valid passport (6+ months)', 'Proof of funds', 'Return ticket', 'Completed application form'],
                ],
                'stops' => [],
                'media' => [
                    ['path' => 'items/japan-evisa/passport-stamp.jpg', 'file_name' => 'passport-stamp.jpg', 'featured' => true, 'description' => 'An entry stamp in a passport'],
                ],
                'options' => [
                    ['name' => 'e-Visa', 'mode' => AvailabilityMode::Unlimited, 'price_minor' => 49900],
                    ['name' => 'In-person appointment', 'mode' => AvailabilityMode::Unlimited, 'price_minor' => 49900],
                ],
            ],
            [
                'type' => ItemType::Tour,
                'name' => 'Bohol Countryside & Chocolate Hills',
                'slug' => 'bohol-countryside',
                'description' => 'A day tour of the Chocolate Hills, the tarsier sanctuary and the Loboc river cruise.',
                'status' => ItemStatus::Pending,
                'profile' => [
                    'max_adults' => 6,
                    'max_kids' => 3,
                    'baggage_allowance_kg' => null,
                    'meeting_point' => 'Tagbilaran Port, Bohol',
                    'inclusions' => ['Van transfers', 'Lunch buffet', 'Entrance fees'],
                    'departs_on' => '2027-03-15',
                    'returns_on' => '2027-03-15',
                ],
                'stops' => [
                    ['sequence' => 1, 'location' => 'Chocolate Hills, Carmen', 'country_code' => 'PH', 'starts_on' => '2027-03-15', 'ends_on' => '2027-03-15', 'latitude' => 9.924700, 'longitude' => 124.136100],
                ],
                'media' => [
                    ['path' => 'items/bohol-countryside/chocolate-hills.jpg', 'file_name' => 'chocolate-hills.jpg', 'featured' => true, 'description' => 'The Chocolate Hills rising above the Bohol forest'],
                ],
                'options' => [
                    ['name' => 'Per person', 'mode' => AvailabilityMode::Capacity, 'price_minor' => 189900, 'batch_quantity' => 15],
                ],
            ],
            [
                'type' => ItemType::Hotel,
                'name' => 'Budget Inn Dumaguete',
                'slug' => 'budget-inn-dumaguete',
                'description' => 'Simple rooms near the Dumaguete public market.',
                'status' => ItemStatus::Rejected,
                'rejection_reason' => 'No photographs, and the itinerary has no meeting point.',
                'profile' => [
                    'max_adults' => 2,
                    'amenities' => ['Fan', 'Shared bathroom'],
                    'check_in_time' => '14:00:00',
                    'check_out_time' => '12:00:00',
                ],
                'stops' => [],
                'media' => [],
                'options' => [
                    ['name' => 'Single Room', 'mode' => AvailabilityMode::Nightly, 'price_minor' => 8000, 'min_nights' => 1, 'max_nights' => 14, 'batch_quantity' => 4],
                ],
            ],
            [
                'type' => ItemType::Tour,
                'name' => 'Manjuyod Sandbar & Dolphin Watching',
                'slug' => 'manjuyod-sandbar',
                'description' => 'An early boat out of Bais to watch spinner dolphins, then a swim on the Manjuyod white sandbar at low tide.',
                'status' => ItemStatus::Draft,
                'profile' => [
                    'max_adults' => 8,
                    'max_kids' => 4,
                    'baggage_allowance_kg' => null,
                    'meeting_point' => 'Bais City Port',
                    'inclusions' => ['Boat transfers', 'Lunch on the sandbar', 'Life vests'],
                    'departs_on' => '2027-02-13',
                    'returns_on' => '2027-02-13',
                ],
                'stops' => [
                    ['sequence' => 1, 'location' => 'Manjuyod Sandbar', 'country_code' => 'PH', 'starts_on' => '2027-02-13', 'ends_on' => '2027-02-13', 'latitude' => 9.684400, 'longitude' => 123.155800],
                ],
                'media' => [
                    ['path' => 'items/manjuyod-sandbar/dolphins.jpg', 'file_name' => 'dolphins.jpg', 'featured' => false, 'description' => 'A spinner dolphin leaping clear of the water'],
                ],
                'options' => [
                    ['name' => 'Boat seat', 'mode' => AvailabilityMode::Capacity, 'price_minor' => 129900, 'batch_quantity' => 12],
                ],
            ],
            [
                'type' => ItemType::Visa,
                'name' => 'Australia Visitor Visa',
                'slug' => 'australia-visitor-visa',
                'description' => 'Visitor visa (subclass 600) applications for Australia, lodged and tracked by our visa desk.',
                'status' => ItemStatus::Approved,
                'profile' => [
                    'processing_days_min' => 20,
                    'processing_days_max' => 35,
                    'validity_days' => 365,
                    'requirements' => ['Valid passport (6+ months)', 'Bank statements for the last 6 months', 'Certificate of employment', 'Travel itinerary'],
                ],
                'stops' => [],
                'media' => [
                    ['path' => 'items/australia-visitor-visa/sydney-harbour.jpg', 'file_name' => 'sydney-harbour.jpg', 'featured' => true, 'description' => 'The Sydney Opera House lit up on the harbour at night'],
                ],
                'options' => [
                    ['name' => 'Tourist stream', 'mode' => AvailabilityMode::Unlimited, 'price_minor' => 89900],
                    ['name' => 'Business visitor stream', 'mode' => AvailabilityMode::Unlimited, 'price_minor' => 119900],
                ],
            ],
        ];
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function zamboanguitaCatalog(): array
    {
        return [
            [
                'type' => ItemType::Tour,
                'name' => 'Siquijor Island Hopping & Falls',
                'slug' => 'siquijor-island-hopping',
                'description' => 'A day of island hopping, Salagdoong cliff diving and the Cambugahay Falls rope swing.',
                'status' => ItemStatus::Published,
                'profile' => [
                    'max_adults' => 8,
                    'max_kids' => 4,
                    'baggage_allowance_kg' => null,
                    'meeting_point' => 'Zamboanguita Port',
                    'inclusions' => ['Boat transfers', 'Lunch', 'Life vests', 'Habal-habal island tour'],
                    'departs_on' => '2026-11-20',
                    'returns_on' => '2026-11-20',
                ],
                'stops' => [
                    ['sequence' => 1, 'location' => 'San Juan, Siquijor', 'country_code' => 'PH', 'starts_on' => '2026-11-20', 'ends_on' => '2026-11-20', 'latitude' => 9.173300, 'longitude' => 123.598000],
                    ['sequence' => 2, 'location' => 'Salagdoong Beach', 'country_code' => 'PH', 'starts_on' => '2026-11-20', 'ends_on' => '2026-11-20', 'latitude' => 9.139200, 'longitude' => 123.655800],
                    ['sequence' => 3, 'location' => 'Cambugahay Falls', 'country_code' => 'PH', 'starts_on' => '2026-11-20', 'ends_on' => '2026-11-20', 'latitude' => 9.171700, 'longitude' => 123.628100],
                ],
                'media' => [
                    ['path' => 'items/siquijor-island-hopping/cambugahay-falls.jpg', 'file_name' => 'cambugahay-falls.jpg', 'featured' => true, 'description' => 'Cambugahay Falls spilling into turquoise pools'],
                    ['path' => 'items/siquijor-island-hopping/salagdoong-cliff.jpg', 'file_name' => 'salagdoong-cliff.jpg', 'featured' => false, 'description' => 'Salagdoong beach, with a rocky islet in clear water'],
                ],
                'options' => [
                    ['name' => 'Solo', 'mode' => AvailabilityMode::Capacity, 'price_minor' => 129900, 'batch_quantity' => 20],
                    ['name' => 'Couple', 'mode' => AvailabilityMode::Capacity, 'price_minor' => 229900, 'batch_quantity' => 20],
                    ['name' => 'Group (5)', 'mode' => AvailabilityMode::Capacity, 'price_minor' => 549900, 'batch_quantity' => 8],
                ],
            ],
            [
                'type' => ItemType::Hotel,
                'name' => 'Zamboanguita Dive Resort',
                'slug' => 'zamboanguita-dive-resort',
                'description' => 'A beachfront resort steps from the Apo Island dive boats, with a house reef out front.',
                'status' => ItemStatus::Published,
                'profile' => [
                    'max_adults' => 3,
                    'amenities' => ['Wi-Fi', 'Air conditioning', 'Dive gear storage', 'Beachfront'],
                    'check_in_time' => '14:00:00',
                    'check_out_time' => '11:00:00',
                ],
                'stops' => [],
                'media' => [
                    ['path' => 'items/zamboanguita-dive-resort/beachfront.jpg', 'file_name' => 'beachfront.jpg', 'featured' => true, 'description' => 'A quiet dark-sand beach lined with palms'],
                    ['path' => 'items/zamboanguita-dive-resort/cabana.jpg', 'file_name' => 'cabana.jpg', 'featured' => false, 'description' => 'Beachfront cottages among coconut palms'],
                ],
                'options' => [
                    ['name' => 'Garden View Room', 'mode' => AvailabilityMode::Nightly, 'price_minor' => 220000, 'min_nights' => 1, 'max_nights' => 21, 'batch_quantity' => 4],
                    ['name' => 'Beachfront Cabana', 'mode' => AvailabilityMode::Nightly, 'price_minor' => 350000, 'min_nights' => 2, 'max_nights' => 14, 'batch_quantity' => 2],
                ],
            ],
            [
                'type' => ItemType::Visa,
                'name' => 'South Korea Tourist e-Visa',
                'slug' => 'south-korea-evisa',
                'description' => 'K-ETA and tourist e-visa processing for South Korea.',
                'status' => ItemStatus::Published,
                'profile' => [
                    'processing_days_min' => 3,
                    'processing_days_max' => 7,
                    'validity_days' => 180,
                    'requirements' => ['Valid passport', 'Proof of funds', 'Confirmed round-trip ticket'],
                ],
                'stops' => [],
                'media' => [
                    ['path' => 'items/south-korea-evisa/keta-approval.jpg', 'file_name' => 'keta-approval.jpg', 'featured' => true, 'description' => 'N Seoul Tower against a golden sunset'],
                ],
                'options' => [
                    ['name' => 'K-ETA', 'mode' => AvailabilityMode::Unlimited, 'price_minor' => 39900],
                    ['name' => 'Express Processing', 'mode' => AvailabilityMode::Unlimited, 'price_minor' => 59900],
                ],
            ],
            [
                'type' => ItemType::Tour,
                'name' => 'Apo Island Snorkeling Day Trip',
                'slug' => 'apo-island-snorkeling',
                'description' => 'Snorkeling with sea turtles in the Apo Island marine sanctuary.',
                'status' => ItemStatus::Pending,
                'profile' => [
                    'max_adults' => 10,
                    'max_kids' => 2,
                    'baggage_allowance_kg' => null,
                    'meeting_point' => 'Malatapay Port, Zamboanguita',
                    'inclusions' => ['Boat transfers', 'Snorkel gear', 'Marine sanctuary fee'],
                    'departs_on' => '2027-03-22',
                    'returns_on' => '2027-03-22',
                ],
                'stops' => [
                    ['sequence' => 1, 'location' => 'Apo Island Marine Sanctuary', 'country_code' => 'PH', 'starts_on' => '2027-03-22', 'ends_on' => '2027-03-22', 'latitude' => 9.073900, 'longitude' => 123.264700],
                ],
                'media' => [
                    ['path' => 'items/apo-island-snorkeling/sea-turtle.jpg', 'file_name' => 'sea-turtle.jpg', 'featured' => true, 'description' => 'A green sea turtle gliding over the reef'],
                ],
                'options' => [
                    ['name' => 'Per person', 'mode' => AvailabilityMode::Capacity, 'price_minor' => 99900, 'batch_quantity' => 15],
                ],
            ],
            [
                'type' => ItemType::Hotel,
                'name' => 'Seaside Inn Zamboanguita',
                'slug' => 'seaside-inn-zamboanguita',
                'description' => 'A budget inn a short tricycle ride from the port.',
                'status' => ItemStatus::Rejected,
                'rejection_reason' => 'No photographs, and the room descriptions are missing.',
                'profile' => [
                    'max_adults' => 2,
                    'amenities' => ['Fan'],
                    'check_in_time' => '13:00:00',
                    'check_out_time' => '11:00:00',
                ],
                'stops' => [],
                'media' => [],
                'options' => [
                    ['name' => 'Single Room', 'mode' => AvailabilityMode::Nightly, 'price_minor' => 7500, 'min_nights' => 1, 'max_nights' => 14, 'batch_quantity' => 3],
                ],
            ],
            [
                'type' => ItemType::Hotel,
                'name' => 'Malatapay Homestay',
                'slug' => 'malatapay-homestay',
                'description' => 'Two family rooms in a bamboo-and-nipa house, a short walk from the Malatapay Wednesday market.',
                'status' => ItemStatus::Draft,
                'profile' => [
                    'max_adults' => 4,
                    'amenities' => ['Fan', 'Shared bathroom', 'Home-cooked breakfast'],
                    'check_in_time' => '14:00:00',
                    'check_out_time' => '11:00:00',
                ],
                'stops' => [],
                'media' => [
                    ['path' => 'items/malatapay-homestay/nipa-hut.jpg', 'file_name' => 'nipa-hut.jpg', 'featured' => false, 'description' => 'Woven bamboo walls under a nipa-leaf roof'],
                ],
                'options' => [
                    ['name' => 'Family Room', 'mode' => AvailabilityMode::Nightly, 'price_minor' => 150000, 'min_nights' => 1, 'max_nights' => 7, 'batch_quantity' => 2],
                ],
            ],
            [
                'type' => ItemType::Tour,
                'name' => 'Twin Lakes Balinsasayao Trek',
                'slug' => 'twin-lakes-balinsasayao',
                'description' => 'A morning trek and kayak on Lake Balinsasayao and Lake Danao in the Twin Lakes Natural Park.',
                'status' => ItemStatus::Approved,
                'profile' => [
                    'max_adults' => 8,
                    'max_kids' => 2,
                    'baggage_allowance_kg' => null,
                    'meeting_point' => 'Sibulan Town Plaza',
                    'inclusions' => ['Van transfers', 'Kayak rental', 'Park entrance fee', 'Packed lunch'],
                    'departs_on' => '2027-03-06',
                    'returns_on' => '2027-03-06',
                ],
                'stops' => [
                    ['sequence' => 1, 'location' => 'Lake Balinsasayao', 'country_code' => 'PH', 'starts_on' => '2027-03-06', 'ends_on' => '2027-03-06', 'latitude' => 9.353300, 'longitude' => 123.178900],
                ],
                'media' => [
                    ['path' => 'items/twin-lakes-balinsasayao/lake.jpg', 'file_name' => 'lake.jpg', 'featured' => true, 'description' => 'A thatched kayak hut on the shore of Lake Balinsasayao'],
                ],
                'options' => [
                    ['name' => 'Per person', 'mode' => AvailabilityMode::Capacity, 'price_minor' => 89900, 'batch_quantity' => 12],
                ],
            ],
        ];
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function tanjayCatalog(): array
    {
        return [
            [
                'type' => ItemType::Tour,
                'name' => 'Seoul & Busan Explorer',
                'slug' => 'seoul-busan-explorer',
                'description' => 'An 8-day loop through Seoul, Busan and Jeju Island, with a Filipino-speaking tour leader.',
                'status' => ItemStatus::Published,
                'profile' => [
                    'max_adults' => 4,
                    'max_kids' => 2,
                    'baggage_allowance_kg' => 20,
                    'meeting_point' => 'Mactan-Cebu International Airport',
                    'inclusions' => ['Return airfare', 'Hotel accommodation', 'Daily breakfast', 'Filipino-speaking tour leader'],
                    'departs_on' => '2027-01-10',
                    'returns_on' => '2027-01-17',
                ],
                'stops' => [
                    ['sequence' => 1, 'location' => 'Seoul', 'country_code' => 'KR', 'starts_on' => '2027-01-10', 'ends_on' => '2027-01-13', 'latitude' => 37.566500, 'longitude' => 126.978000],
                    ['sequence' => 2, 'location' => 'Busan', 'country_code' => 'KR', 'starts_on' => '2027-01-14', 'ends_on' => '2027-01-15', 'latitude' => 35.179600, 'longitude' => 129.075600],
                    ['sequence' => 3, 'location' => 'Jeju Island', 'country_code' => 'KR', 'starts_on' => '2027-01-16', 'ends_on' => '2027-01-17', 'latitude' => 33.499600, 'longitude' => 126.531200],
                ],
                'media' => [
                    ['path' => 'items/seoul-busan-explorer/seoul-palace.jpg', 'file_name' => 'seoul-palace.jpg', 'featured' => true, 'description' => 'Gyeonghoeru pavilion at Gyeongbokgung Palace, reflected in its pond'],
                    ['path' => 'items/seoul-busan-explorer/jeju-coast.jpg', 'file_name' => 'jeju-coast.jpg', 'featured' => false, 'description' => 'Blue hydrangeas in front of Seongsan Ilchulbong on Jeju at dusk'],
                ],
                'options' => [
                    ['name' => 'Solo', 'mode' => AvailabilityMode::Capacity, 'price_minor' => 589900, 'batch_quantity' => 16],
                    ['name' => 'Couple', 'mode' => AvailabilityMode::Capacity, 'price_minor' => 1099900, 'batch_quantity' => 16],
                    ['name' => 'Family (5)', 'mode' => AvailabilityMode::Capacity, 'price_minor' => 2599900, 'batch_quantity' => 6],
                ],
            ],
            [
                'type' => ItemType::Hotel,
                'name' => 'Tanjay Heritage Hotel',
                'slug' => 'tanjay-heritage-hotel',
                'description' => 'A restored ancestral house turned boutique hotel in the heart of Tanjay City.',
                'status' => ItemStatus::Published,
                'profile' => [
                    'max_adults' => 2,
                    'amenities' => ['Wi-Fi', 'Air conditioning', 'Breakfast included', 'Courtyard garden'],
                    'check_in_time' => '14:00:00',
                    'check_out_time' => '12:00:00',
                ],
                'stops' => [],
                'media' => [
                    ['path' => 'items/tanjay-heritage-hotel/courtyard.jpg', 'file_name' => 'courtyard.jpg', 'featured' => true, 'description' => 'The year 1917 over the gate of an old house, between potted plants'],
                    ['path' => 'items/tanjay-heritage-hotel/suite.jpg', 'file_name' => 'suite.jpg', 'featured' => false, 'description' => 'A canopy bed in a high-ceilinged suite'],
                ],
                'options' => [
                    ['name' => 'Deluxe Room', 'mode' => AvailabilityMode::Nightly, 'price_minor' => 180000, 'min_nights' => 1, 'max_nights' => 30, 'batch_quantity' => 5],
                    ['name' => 'Suite', 'mode' => AvailabilityMode::Nightly, 'price_minor' => 320000, 'min_nights' => 1, 'max_nights' => 14, 'batch_quantity' => 2],
                ],
            ],
            [
                'type' => ItemType::Visa,
                'name' => 'Taiwan Tourist e-Visa',
                'slug' => 'taiwan-evisa',
                'description' => 'Tourist e-visa processing for Taiwan.',
                'status' => ItemStatus::Published,
                'profile' => [
                    'processing_days_min' => 4,
                    'processing_days_max' => 8,
                    'validity_days' => 90,
                    'requirements' => ['Valid passport (6+ months)', 'Proof of funds', 'Return ticket'],
                ],
                'stops' => [],
                'media' => [
                    ['path' => 'items/taiwan-evisa/taipei-101.jpg', 'file_name' => 'taipei-101.jpg', 'featured' => true, 'description' => 'Taipei 101 rising above the city in the evening light'],
                ],
                'options' => [
                    ['name' => 'e-Visa', 'mode' => AvailabilityMode::Unlimited, 'price_minor' => 45900],
                    ['name' => 'Expedited e-Visa', 'mode' => AvailabilityMode::Unlimited, 'price_minor' => 65900],
                ],
            ],
            [
                'type' => ItemType::Tour,
                'name' => 'Negros Oriental Waterfalls Tour',
                'slug' => 'negros-oriental-waterfalls',
                'description' => 'A day trip to Casaroro Falls and Pulangbato Falls, with a stop at Forest Camp.',
                'status' => ItemStatus::Pending,
                'profile' => [
                    'max_adults' => 6,
                    'max_kids' => 3,
                    'baggage_allowance_kg' => null,
                    'meeting_point' => 'Tanjay City Plaza',
                    'inclusions' => ['Van transfers', 'Lunch', 'Entrance fees'],
                    'departs_on' => '2027-03-18',
                    'returns_on' => '2027-03-18',
                ],
                'stops' => [
                    ['sequence' => 1, 'location' => 'Casaroro Falls, Valencia', 'country_code' => 'PH', 'starts_on' => '2027-03-18', 'ends_on' => '2027-03-18', 'latitude' => 9.260000, 'longitude' => 123.209400],
                ],
                'media' => [
                    ['path' => 'items/negros-oriental-waterfalls/casaroro-falls.jpg', 'file_name' => 'casaroro-falls.jpg', 'featured' => true, 'description' => 'Casaroro Falls dropping into a rocky forest gorge'],
                ],
                'options' => [
                    ['name' => 'Per person', 'mode' => AvailabilityMode::Capacity, 'price_minor' => 149900, 'batch_quantity' => 12],
                ],
            ],
            [
                'type' => ItemType::Hotel,
                'name' => 'Tanjay Budget Lodge',
                'slug' => 'tanjay-budget-lodge',
                'description' => 'Basic rooms near the Tanjay public terminal.',
                'status' => ItemStatus::Rejected,
                'rejection_reason' => 'No photographs, and the room descriptions are missing.',
                'profile' => [
                    'max_adults' => 2,
                    'amenities' => ['Fan', 'Shared bathroom'],
                    'check_in_time' => '14:00:00',
                    'check_out_time' => '12:00:00',
                ],
                'stops' => [],
                'media' => [],
                'options' => [
                    ['name' => 'Single Room', 'mode' => AvailabilityMode::Nightly, 'price_minor' => 7000, 'min_nights' => 1, 'max_nights' => 14, 'batch_quantity' => 3],
                ],
            ],
            [
                'type' => ItemType::Visa,
                'name' => 'China Tourist Visa',
                'slug' => 'china-tourist-visa',
                'description' => 'Single-entry tourist (L) visa applications for China, filed through the visa centre in Manila.',
                'status' => ItemStatus::Draft,
                'profile' => [
                    'processing_days_min' => 4,
                    'processing_days_max' => 10,
                    'validity_days' => 90,
                    'requirements' => ['Valid passport (6+ months)', 'Hotel bookings', 'Return ticket', 'Bank certificate'],
                ],
                'stops' => [],
                'media' => [
                    ['path' => 'items/china-tourist-visa/great-wall.jpg', 'file_name' => 'great-wall.jpg', 'featured' => false, 'description' => 'The Great Wall winding over green mountains'],
                ],
                'options' => [
                    ['name' => 'Single entry', 'mode' => AvailabilityMode::Unlimited, 'price_minor' => 69900],
                ],
            ],
            [
                'type' => ItemType::Hotel,
                'name' => 'Tanjay Riverside Inn',
                'slug' => 'tanjay-riverside-inn',
                'description' => 'Quiet rooms on the Tanjay River, with outrigger boat trips from the inn\'s own landing.',
                'status' => ItemStatus::Approved,
                'profile' => [
                    'max_adults' => 2,
                    'amenities' => ['Wi-Fi', 'Air conditioning', 'River landing', 'Breakfast included'],
                    'check_in_time' => '14:00:00',
                    'check_out_time' => '12:00:00',
                ],
                'stops' => [],
                'media' => [
                    ['path' => 'items/tanjay-riverside-inn/river-view.jpg', 'file_name' => 'river-view.jpg', 'featured' => true, 'description' => 'Outrigger boats moored along a quiet tree-lined river'],
                ],
                'options' => [
                    ['name' => 'River Room', 'mode' => AvailabilityMode::Nightly, 'price_minor' => 150000, 'min_nights' => 1, 'max_nights' => 14, 'batch_quantity' => 4],
                ],
            ],
        ];
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function dauinCatalog(): array
    {
        return [
            [
                'type' => ItemType::Tour,
                'name' => 'Apo Island Dive & Snorkel Trip',
                'slug' => 'apo-island-dive-snorkel',
                'description' => 'A boat trip from Dauin to Apo Island for guided dives or snorkeling with sea turtles.',
                'status' => ItemStatus::Published,
                'profile' => [
                    'max_adults' => 8,
                    'max_kids' => 2,
                    'baggage_allowance_kg' => null,
                    'meeting_point' => 'Dauin Poblacion Beach',
                    'inclusions' => ['Boat transfers', 'Dive or snorkel guide', 'Lunch', 'Marine sanctuary fee'],
                    'departs_on' => '2026-11-24',
                    'returns_on' => '2026-11-24',
                ],
                'stops' => [
                    ['sequence' => 1, 'location' => 'Dauin Poblacion Beach', 'country_code' => 'PH', 'starts_on' => '2026-11-24', 'ends_on' => '2026-11-24', 'latitude' => 9.191700, 'longitude' => 123.263900],
                    ['sequence' => 2, 'location' => 'Apo Island Marine Sanctuary', 'country_code' => 'PH', 'starts_on' => '2026-11-24', 'ends_on' => '2026-11-24', 'latitude' => 9.073900, 'longitude' => 123.264700],
                ],
                'media' => [
                    ['path' => 'items/apo-island-dive-snorkel/sea-turtle.jpg', 'file_name' => 'sea-turtle.jpg', 'featured' => true, 'description' => 'A sea turtle resting among soft corals off Apo Island'],
                    ['path' => 'items/apo-island-dive-snorkel/reef.jpg', 'file_name' => 'reef.jpg', 'featured' => false, 'description' => 'Branching coral on a shallow reef'],
                ],
                'options' => [
                    ['name' => 'Solo', 'mode' => AvailabilityMode::Capacity, 'price_minor' => 149900, 'batch_quantity' => 20],
                    ['name' => 'Couple', 'mode' => AvailabilityMode::Capacity, 'price_minor' => 279900, 'batch_quantity' => 20],
                    ['name' => 'Group (5)', 'mode' => AvailabilityMode::Capacity, 'price_minor' => 649900, 'batch_quantity' => 8],
                ],
            ],
            [
                'type' => ItemType::Hotel,
                'name' => 'Dauin Beach Villas',
                'slug' => 'dauin-beach-villas',
                'description' => 'Garden rooms and beachfront villas a short walk from Dauin\'s muck-dive sites.',
                'status' => ItemStatus::Published,
                'profile' => [
                    'max_adults' => 3,
                    'amenities' => ['Wi-Fi', 'Air conditioning', 'Pool', 'Dive gear rinse area'],
                    'check_in_time' => '14:00:00',
                    'check_out_time' => '11:00:00',
                ],
                'stops' => [],
                'media' => [
                    ['path' => 'items/dauin-beach-villas/pool.jpg', 'file_name' => 'pool.jpg', 'featured' => true, 'description' => 'Palm trees reflected in the clear water of the pool'],
                    ['path' => 'items/dauin-beach-villas/villa.jpg', 'file_name' => 'villa.jpg', 'featured' => false, 'description' => 'Thatched beach cottages over calm water, a boat moored alongside'],
                ],
                'options' => [
                    ['name' => 'Garden Room', 'mode' => AvailabilityMode::Nightly, 'price_minor' => 250000, 'min_nights' => 1, 'max_nights' => 21, 'batch_quantity' => 4],
                    ['name' => 'Beach Villa', 'mode' => AvailabilityMode::Nightly, 'price_minor' => 400000, 'min_nights' => 2, 'max_nights' => 14, 'batch_quantity' => 2],
                ],
            ],
            [
                'type' => ItemType::Visa,
                'name' => 'Singapore Tourist e-Visa',
                'slug' => 'singapore-evisa',
                'description' => 'Tourist visa processing for Singapore.',
                'status' => ItemStatus::Published,
                'profile' => [
                    'processing_days_min' => 3,
                    'processing_days_max' => 6,
                    'validity_days' => 30,
                    'requirements' => ['Valid passport (6+ months)', 'Proof of funds', 'Return ticket'],
                ],
                'stops' => [],
                'media' => [
                    ['path' => 'items/singapore-evisa/marina-bay.jpg', 'file_name' => 'marina-bay.jpg', 'featured' => true, 'description' => 'The lotus-shaped ArtScience Museum on Marina Bay'],
                ],
                'options' => [
                    ['name' => 'e-Visa', 'mode' => AvailabilityMode::Unlimited, 'price_minor' => 42900],
                    ['name' => 'Express Processing', 'mode' => AvailabilityMode::Unlimited, 'price_minor' => 62900],
                ],
            ],
            [
                'type' => ItemType::Tour,
                'name' => 'Dauin Mangrove Kayak Tour',
                'slug' => 'dauin-mangrove-kayak',
                'description' => 'A guided morning paddle through the Dauin river mangroves.',
                'status' => ItemStatus::Pending,
                'profile' => [
                    'max_adults' => 8,
                    'max_kids' => 2,
                    'baggage_allowance_kg' => null,
                    'meeting_point' => 'Dauin Poblacion Beach',
                    'inclusions' => ['Kayak and paddle', 'Life vest', 'Guide'],
                    'departs_on' => '2027-03-26',
                    'returns_on' => '2027-03-26',
                ],
                'stops' => [
                    ['sequence' => 1, 'location' => 'Dauin River Mouth', 'country_code' => 'PH', 'starts_on' => '2027-03-26', 'ends_on' => '2027-03-26', 'latitude' => 9.194000, 'longitude' => 123.265000],
                ],
                'media' => [
                    ['path' => 'items/dauin-mangrove-kayak/mangrove.jpg', 'file_name' => 'mangrove.jpg', 'featured' => true, 'description' => 'A kayaker paddling between mangrove trees'],
                ],
                'options' => [
                    ['name' => 'Per person', 'mode' => AvailabilityMode::Capacity, 'price_minor' => 69900, 'batch_quantity' => 12],
                ],
            ],
            [
                'type' => ItemType::Hotel,
                'name' => 'Dauin Backpackers Hostel',
                'slug' => 'dauin-backpackers-hostel',
                'description' => 'Dorm beds near the Dauin market.',
                'status' => ItemStatus::Rejected,
                'rejection_reason' => 'No photographs, and the room descriptions are missing.',
                'profile' => [
                    'max_adults' => 1,
                    'amenities' => ['Fan', 'Shared bathroom'],
                    'check_in_time' => '14:00:00',
                    'check_out_time' => '11:00:00',
                ],
                'stops' => [],
                'media' => [],
                'options' => [
                    ['name' => 'Dorm Bed', 'mode' => AvailabilityMode::Nightly, 'price_minor' => 50000, 'min_nights' => 1, 'max_nights' => 14, 'batch_quantity' => 8],
                ],
            ],
            [
                'type' => ItemType::Tour,
                'name' => 'Dauin Muck Diving Weekend',
                'slug' => 'dauin-muck-diving',
                'description' => 'Two days of guided shore and boat dives on Dauin\'s black-sand slopes, known for nudibranchs and frogfish.',
                'status' => ItemStatus::Draft,
                'profile' => [
                    'max_adults' => 6,
                    'max_kids' => 0,
                    'baggage_allowance_kg' => null,
                    'meeting_point' => 'Dauin Poblacion Beach',
                    'inclusions' => ['Four guided dives', 'Tanks and weights', 'Lunch both days'],
                    'departs_on' => '2027-02-20',
                    'returns_on' => '2027-02-21',
                ],
                'stops' => [
                    ['sequence' => 1, 'location' => 'Dauin Marine Sanctuary', 'country_code' => 'PH', 'starts_on' => '2027-02-20', 'ends_on' => '2027-02-21', 'latitude' => 9.191000, 'longitude' => 123.265000],
                ],
                'media' => [
                    ['path' => 'items/dauin-muck-diving/nudibranch.jpg', 'file_name' => 'nudibranch.jpg', 'featured' => false, 'description' => 'A green-striped nudibranch with orange gills on the reef'],
                ],
                'options' => [
                    ['name' => 'Diver', 'mode' => AvailabilityMode::Capacity, 'price_minor' => 349900, 'batch_quantity' => 6],
                ],
            ],
            [
                'type' => ItemType::Visa,
                'name' => 'Schengen Visa Assistance',
                'slug' => 'schengen-visa-assistance',
                'description' => 'Short-stay Schengen visa applications, from booking the appointment to the interview checklist.',
                'status' => ItemStatus::Approved,
                'profile' => [
                    'processing_days_min' => 15,
                    'processing_days_max' => 30,
                    'validity_days' => 90,
                    'requirements' => ['Valid passport (3+ months past the trip)', 'Travel insurance', 'Proof of accommodation', 'Bank statements'],
                ],
                'stops' => [],
                'media' => [
                    ['path' => 'items/schengen-visa-assistance/eiffel-tower.jpg', 'file_name' => 'eiffel-tower.jpg', 'featured' => true, 'description' => 'The Eiffel Tower framed by spring blossoms'],
                ],
                'options' => [
                    ['name' => 'Short-stay visa', 'mode' => AvailabilityMode::Unlimited, 'price_minor' => 99900],
                ],
            ],
        ];
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function bayawanCatalog(): array
    {
        return [
            [
                'type' => ItemType::Tour,
                'name' => 'Mabinay Caves Adventure Day Tour',
                'slug' => 'mabinay-caves-adventure',
                'description' => 'A guided day of cave exploring in Mabinay, with a lunch stop on the way back to Bayawan.',
                'status' => ItemStatus::Published,
                'profile' => [
                    'max_adults' => 8,
                    'max_kids' => 2,
                    'baggage_allowance_kg' => null,
                    'meeting_point' => 'Bayawan City Hall',
                    'inclusions' => ['Van transfers', 'Cave guide', 'Helmets and headlamps', 'Lunch'],
                    'departs_on' => '2026-11-27',
                    'returns_on' => '2026-11-27',
                ],
                'stops' => [
                    ['sequence' => 1, 'location' => 'Bayawan City Hall', 'country_code' => 'PH', 'starts_on' => '2026-11-27', 'ends_on' => '2026-11-27', 'latitude' => 9.366700, 'longitude' => 122.804200],
                    ['sequence' => 2, 'location' => 'Mabinay Caves', 'country_code' => 'PH', 'starts_on' => '2026-11-27', 'ends_on' => '2026-11-27', 'latitude' => 9.725800, 'longitude' => 122.918600],
                ],
                'media' => [
                    ['path' => 'items/mabinay-caves-adventure/cave-entrance.jpg', 'file_name' => 'cave-entrance.jpg', 'featured' => true, 'description' => 'Daylight falling through a cave opening onto green plants'],
                    ['path' => 'items/mabinay-caves-adventure/stalactites.jpg', 'file_name' => 'stalactites.jpg', 'featured' => false, 'description' => 'Stalactites hanging over a lit walkway inside a cave'],
                ],
                'options' => [
                    ['name' => 'Solo', 'mode' => AvailabilityMode::Capacity, 'price_minor' => 119900, 'batch_quantity' => 16],
                    ['name' => 'Couple', 'mode' => AvailabilityMode::Capacity, 'price_minor' => 219900, 'batch_quantity' => 16],
                    ['name' => 'Group (5)', 'mode' => AvailabilityMode::Capacity, 'price_minor' => 499900, 'batch_quantity' => 6],
                ],
            ],
            [
                'type' => ItemType::Hotel,
                'name' => 'Bayawan Sunrise Hotel',
                'slug' => 'bayawan-sunrise-hotel',
                'description' => 'A comfortable city hotel a few minutes from the Bayawan boulevard.',
                'status' => ItemStatus::Published,
                'profile' => [
                    'max_adults' => 3,
                    'amenities' => ['Wi-Fi', 'Air conditioning', 'Breakfast included', 'Parking'],
                    'check_in_time' => '14:00:00',
                    'check_out_time' => '12:00:00',
                ],
                'stops' => [],
                'media' => [
                    ['path' => 'items/bayawan-sunrise-hotel/lobby.jpg', 'file_name' => 'lobby.jpg', 'featured' => true, 'description' => 'A long white lobby with sofas under crystal chandeliers'],
                    ['path' => 'items/bayawan-sunrise-hotel/family-room.jpg', 'file_name' => 'family-room.jpg', 'featured' => false, 'description' => 'A hotel room with two single beds and a writing desk'],
                ],
                'options' => [
                    ['name' => 'Standard Room', 'mode' => AvailabilityMode::Nightly, 'price_minor' => 200000, 'min_nights' => 1, 'max_nights' => 30, 'batch_quantity' => 5],
                    ['name' => 'Family Room', 'mode' => AvailabilityMode::Nightly, 'price_minor' => 340000, 'min_nights' => 1, 'max_nights' => 14, 'batch_quantity' => 2],
                ],
            ],
            [
                'type' => ItemType::Visa,
                'name' => 'Vietnam Tourist e-Visa',
                'slug' => 'vietnam-evisa',
                'description' => 'Tourist e-visa processing for Vietnam.',
                'status' => ItemStatus::Published,
                'profile' => [
                    'processing_days_min' => 3,
                    'processing_days_max' => 5,
                    'validity_days' => 90,
                    'requirements' => ['Valid passport (6+ months)', 'Passport-size photo', 'Return ticket'],
                ],
                'stops' => [],
                'media' => [
                    ['path' => 'items/vietnam-evisa/ha-long-bay.jpg', 'file_name' => 'ha-long-bay.jpg', 'featured' => true, 'description' => 'Limestone islands rising from the water of Ha Long Bay'],
                ],
                'options' => [
                    ['name' => 'e-Visa', 'mode' => AvailabilityMode::Unlimited, 'price_minor' => 34900],
                    ['name' => 'Express Processing', 'mode' => AvailabilityMode::Unlimited, 'price_minor' => 54900],
                ],
            ],
            [
                'type' => ItemType::Tour,
                'name' => 'Bayawan Heritage & Sunset Tour',
                'slug' => 'bayawan-heritage-sunset',
                'description' => 'An afternoon city tour ending with sunset on the Bayawan boulevard.',
                'status' => ItemStatus::Pending,
                'profile' => [
                    'max_adults' => 10,
                    'max_kids' => 4,
                    'baggage_allowance_kg' => null,
                    'meeting_point' => 'Bayawan City Hall',
                    'inclusions' => ['Tricycle transfers', 'Local guide', 'Merienda'],
                    'departs_on' => '2027-03-29',
                    'returns_on' => '2027-03-29',
                ],
                'stops' => [
                    ['sequence' => 1, 'location' => 'Bayawan Boulevard', 'country_code' => 'PH', 'starts_on' => '2027-03-29', 'ends_on' => '2027-03-29', 'latitude' => 9.362000, 'longitude' => 122.801000],
                ],
                'media' => [
                    ['path' => 'items/bayawan-heritage-sunset/boulevard.jpg', 'file_name' => 'boulevard.jpg', 'featured' => true, 'description' => 'A fisherman pushing a net through the shallows off Bayawan boulevard at dusk'],
                ],
                'options' => [
                    ['name' => 'Per person', 'mode' => AvailabilityMode::Capacity, 'price_minor' => 59900, 'batch_quantity' => 15],
                ],
            ],
            [
                'type' => ItemType::Hotel,
                'name' => 'Bayawan Transient House',
                'slug' => 'bayawan-transient-house',
                'description' => 'Simple rooms near the Bayawan public market.',
                'status' => ItemStatus::Rejected,
                'rejection_reason' => 'No photographs, and the room descriptions are missing.',
                'profile' => [
                    'max_adults' => 2,
                    'amenities' => ['Fan'],
                    'check_in_time' => '14:00:00',
                    'check_out_time' => '12:00:00',
                ],
                'stops' => [],
                'media' => [],
                'options' => [
                    ['name' => 'Single Room', 'mode' => AvailabilityMode::Nightly, 'price_minor' => 6500, 'min_nights' => 1, 'max_nights' => 14, 'batch_quantity' => 3],
                ],
            ],
            [
                'type' => ItemType::Tour,
                'name' => 'Bayawan Mangrove & Bird Watching',
                'slug' => 'bayawan-mangrove',
                'description' => 'A guided morning walk through the Bayawan mangroves, spotting herons and kingfishers.',
                'status' => ItemStatus::Draft,
                'profile' => [
                    'max_adults' => 10,
                    'max_kids' => 4,
                    'baggage_allowance_kg' => null,
                    'meeting_point' => 'Bayawan City Hall',
                    'inclusions' => ['Local guide', 'Binoculars', 'Merienda'],
                    'departs_on' => '2027-02-27',
                    'returns_on' => '2027-02-27',
                ],
                'stops' => [
                    ['sequence' => 1, 'location' => 'Bayawan Mangrove Park', 'country_code' => 'PH', 'starts_on' => '2027-02-27', 'ends_on' => '2027-02-27', 'latitude' => 9.370000, 'longitude' => 122.810000],
                ],
                'media' => [
                    ['path' => 'items/bayawan-mangrove/heron.jpg', 'file_name' => 'heron.jpg', 'featured' => false, 'description' => 'A striated heron wading in shallow water'],
                ],
                'options' => [
                    ['name' => 'Per person', 'mode' => AvailabilityMode::Capacity, 'price_minor' => 49900, 'batch_quantity' => 15],
                ],
            ],
            [
                'type' => ItemType::Visa,
                'name' => 'United Kingdom Visitor Visa',
                'slug' => 'uk-visitor-visa',
                'description' => 'Standard visitor visa applications for the United Kingdom, with document checks before the biometrics appointment.',
                'status' => ItemStatus::Approved,
                'profile' => [
                    'processing_days_min' => 15,
                    'processing_days_max' => 21,
                    'validity_days' => 180,
                    'requirements' => ['Valid passport', 'Bank statements for the last 6 months', 'Proof of employment', 'Travel itinerary'],
                ],
                'stops' => [],
                'media' => [
                    ['path' => 'items/uk-visitor-visa/tower-bridge.jpg', 'file_name' => 'tower-bridge.jpg', 'featured' => true, 'description' => 'Tower Bridge lit up over the Thames at dusk'],
                ],
                'options' => [
                    ['name' => 'Standard visitor visa', 'mode' => AvailabilityMode::Unlimited, 'price_minor' => 109900],
                ],
            ],
        ];
    }
}
