<?php

use App\Enums\AuditAction;
use App\Enums\InventoryBatchReason;
use App\Enums\ItemStatus;
use App\Enums\ItemType;
use App\Enums\Role;
use App\Models\AuditEvent;
use App\Models\HotelProfile;
use App\Models\InventoryBatch;
use App\Models\Item;
use App\Models\ItineraryStop;
use App\Models\Media;
use App\Models\Option;
use App\Models\Tenant;
use App\Models\TourProfile;
use App\Models\User;
use App\Models\VisaProfile;
use App\Services\Inventory\AvailabilityService;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

use function Pest\Laravel\seed;

test('every seeded customer belongs to one agency, and only the super admin belongs to none', function () {
    seed(DatabaseSeeder::class);

    expect(User::query()->whereNull('tenant_id')->pluck('username')->all())->toBe(['superadmin'])
        ->and(User::query()->where('username', 'customer')->value('tenant_id'))->toBe('dumaguete');
});

test('each agency\'s seeded bookings, wishlists and notifications are its own customers\'', function () {
    seed(DatabaseSeeder::class);

    // Iterated on the builder: the stancl base model's TenantCollection is not
    // generic, so a fetched collection would lose the Tenant type.
    Tenant::query()->each(function (Tenant $tenant): void {
        $customerIds = $tenant->customers()->pluck('id')->all();

        $seeded = withinTenant($tenant, fn (): array => [
            'booking' => DB::table('bookings')->distinct()->pluck('customer_id')->all(),
            'wishlist' => DB::table('wishlist_items')->distinct()->pluck('customer_id')->all(),
            'notification' => DB::table('notifications')->distinct()->pluck('user_id')->all(),
        ]);

        foreach ($seeded as $table => $ids) {
            expect($ids)->not->toBeEmpty("{$tenant->id} has no seeded {$table} rows")
                ->and(array_diff($ids, $customerIds))->toBe([], "{$tenant->id} has a {$table} row for someone else's customer");
        }
    });

    expect(User::query()->where('role', Role::Customer)->count())->toBe(21);
});

test('every seeded catalog row obeys the models\' own rules, and its media are on the agency\'s disk', function () {
    seed(DatabaseSeeder::class);

    Tenant::query()->each(function (Tenant $tenant): void {
        withinTenant($tenant, function () use ($tenant): void {
            // The seeder writes raw rows; saving each through its model runs
            // the checks a real write would (type, date ranges, coordinates,
            // modes and lengths of stay).
            foreach ([TourProfile::class, VisaProfile::class, HotelProfile::class, ItineraryStop::class, Option::class, InventoryBatch::class] as $model) {
                $model::query()->each(fn (Model $row) => $row->save());
            }

            expect(Item::count())->toBeGreaterThan(0, "{$tenant->id} has no seeded items")
                ->and(Media::query()->where('disk', '!=', Media::DISK)->count())->toBe(0, "{$tenant->id} has media on another disk");
        });
    });
});

test('every agency seeds a listing in each status, with the history that led to it', function () {
    seed(DatabaseSeeder::class);

    $trailOf = [
        ItemStatus::Draft->value => [AuditAction::ItemCreated],
        ItemStatus::Pending->value => [AuditAction::ItemCreated, AuditAction::ItemSubmitted],
        ItemStatus::Approved->value => [AuditAction::ItemCreated, AuditAction::ItemSubmitted, AuditAction::ItemApproved],
        ItemStatus::Rejected->value => [AuditAction::ItemCreated, AuditAction::ItemSubmitted, AuditAction::ItemRejected],
        ItemStatus::Published->value => [AuditAction::ItemCreated, AuditAction::ItemSubmitted, AuditAction::ItemApproved, AuditAction::ItemPublished],
    ];

    Tenant::query()->each(function (Tenant $tenant) use ($trailOf): void {
        withinTenant($tenant, function () use ($tenant, $trailOf): void {
            $items = Item::query()->get();

            expect($items->map(fn (Item $item): int => $item->item_status->value)->unique()->sort()->values()->all())
                ->toBe(array_keys($trailOf), "{$tenant->id} lacks a listing in some status");

            foreach ($items as $item) {
                $trail = AuditEvent::query()
                    ->where('subject_type', 'item')
                    ->where('subject_id', $item->id)
                    ->orderBy('created_at')
                    ->pluck('action')
                    ->all();

                expect($trail)->toBe($trailOf[$item->item_status->value], "{$tenant->id}'s {$item->name} has the wrong history");
            }
        });
    });
});

test('no seeded visa has a picture, while other listings do', function () {
    seed(DatabaseSeeder::class);

    Tenant::query()->each(function (Tenant $tenant): void {
        $types = withinTenant($tenant, fn (): array => Item::query()->whereHas('media')->get()->pluck('item_type')->unique()->all());

        expect($types)->not->toBeEmpty("{$tenant->id} has no listing with a picture")
            ->and($types)->not->toContain(ItemType::Visa);
    });
});

test('every seeded photo is a real image on the agency\'s disk, described for screen readers', function () {
    seed(DatabaseSeeder::class);

    $tenant = Tenant::query()->findOrFail('dumaguete');
    $media = withinTenant($tenant, fn () => Media::query()->get()->map(fn (Media $media): array => [
        'description' => $media->description,
        'image' => getimagesizefromstring((string) Storage::disk(Media::DISK)->get($media->path))[2] ?? null,
    ]));

    expect($media)->not->toBeEmpty()
        ->and($media->pluck('image')->unique()->all())->toBe([IMAGETYPE_JPEG])
        ->and($media->pluck('description')->filter()->count())->toBe($media->count());
});

test('every seeded option that tracks stock opens with one InitialStock batch, added by the agency\'s own staff', function () {
    seed(DatabaseSeeder::class);

    $dumaguete = Tenant::query()->findOrFail('dumaguete');

    $seeded = withinTenant($dumaguete, fn (): array => [
        'capacity' => Option::query()->orderBy('id')->get()->mapWithKeys(fn (Option $option): array => [
            $option->name => app(AvailabilityService::class)->capacityOf($option),
        ])->all(),
        'reasons' => InventoryBatch::query()->distinct()->pluck('reason')->all(),
        'added_by' => InventoryBatch::query()->distinct()->pluck('added_by')->all(),
    ]);

    expect($seeded['capacity'])->toBe([
        'Solo' => 20,
        'Couple' => 20,
        'Family (5)' => 10,
        'Room 101' => 2,
        'Standard Double, 2 Queen Beds' => 3,
        'e-Visa' => 0,
        'In-person appointment' => 0,
        'Per person' => 15,
        'Single Room' => 4,
        'Boat seat' => 12,
        'Tourist stream' => 0,
        'Business visitor stream' => 0,
    ]);

    expect($seeded['reasons'])->toBe([InventoryBatchReason::InitialStock]);

    expect(User::query()->whereIn('id', $seeded['added_by'])->where('tenant_id', 'dumaguete')->whereIn('role', Role::tenantRoles())->count())
        ->toBe(count($seeded['added_by']));
});
