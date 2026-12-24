<?php

use App\Enums\ItemType;
use App\Enums\Role;
use App\Models\Booking;
use App\Models\Item;
use App\Models\Media;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Demo\DemoCheck;
use App\Services\Demo\DemoCredentials;
use Database\Seeders\Demo\DemoSeeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

use function Pest\Laravel\assertDatabaseCount;
use function Pest\Laravel\seed;

beforeEach(function () {
    useDemoSignIns();
});

test('the demo seeds three whole agencies, and seeding it again only adds what is missing', function () {
    Http::preventStrayRequests();

    $counts = function (): array {
        $counts = ['users' => User::count(), 'subscription_payments' => DB::table('subscription_payments')->count()];

        Tenant::query()->each(function (Tenant $tenant) use (&$counts): void {
            $counts[$tenant->id] = withinTenant($tenant, fn (): array => [
                'tours' => Item::query()->where('item_type', ItemType::Tour)->count(),
                'visas' => Item::query()->where('item_type', ItemType::Visa)->count(),
                'hotels' => Item::query()->where('item_type', ItemType::Hotel)->count(),
                'photos' => Media::count(),
                'bookings' => Booking::count(),
            ]);
        });

        return $counts;
    };
    $agency = ['tours' => 10, 'visas' => 10, 'hotels' => 10, 'photos' => 60, 'bookings' => 15];
    // One super admin, teams of six, five and four, and 15 customers each.
    $expected = ['users' => 61, 'subscription_payments' => 3, 'bayawan' => $agency, 'tenant-360degrees' => $agency, 'zamboanguita' => $agency];

    seed(DemoSeeder::class);

    expect($counts())->toEqual($expected)
        ->and(array_filter(app(DemoCheck::class)->run(), fn (array $finding): bool => ! $finding['ok']))->toBe([]);

    seed(DemoSeeder::class);

    expect($counts())->toEqual($expected);

    // As on an agency seeded before its listings had more than one picture:
    // seeding again adds the missing ones and nothing else.
    $bayawan = Tenant::query()->findOrFail('bayawan');
    withinTenant($bayawan, fn () => Media::query()->whereNull('featured_for_item_id')->forceDelete());

    seed(DemoSeeder::class);

    expect($counts())->toEqual($expected);

    // The accounts file lists everyone with the password that opens the
    // account, and refuses to list one that no longer does.
    $accounts = app(DemoCredentials::class)->toMarkdown();

    foreach (User::query()->get() as $user) {
        expect($accounts)->toContain("| {$user->full_name} | {$user->email} |");
    }

    User::query()->where('role', Role::Staff)->firstOrFail()->update(['password' => 'Changed-by-hand-1']);

    expect(fn () => app(DemoCredentials::class)->toMarkdown())->toThrow(LogicException::class, 'is not the one it was seeded with');
});

test('the demo is not seeded at all while a sign-in has no password set', function () {
    config(['demo.passwords.manager' => null]);

    expect(fn () => seed(DemoSeeder::class))->toThrow(RuntimeException::class, 'DEMO_MANAGER_PASSWORD');

    assertDatabaseCount('users', 0);
    assertDatabaseCount('tenants', 0);
});
