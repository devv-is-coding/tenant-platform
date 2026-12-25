<?php

use App\Concerns\RunsInTenant;
use App\Enums\PaymentMethod;
use App\Enums\PlanTier;
use App\Enums\Role;
use App\Enums\TenantStatus;
use App\Models\Booking;
use App\Models\BookingLine;
use App\Models\CustomerTransfer;
use App\Models\HotelProfile;
use App\Models\InventoryBatch;
use App\Models\Item;
use App\Models\ItineraryStop;
use App\Models\Option;
use App\Models\Payment;
use App\Models\RestoreRequest;
use App\Models\Subscription;
use App\Models\SubscriptionInvoice;
use App\Models\SubscriptionPayment;
use App\Models\Tenant;
use App\Models\TourProfile;
use App\Models\User;
use App\Services\Booking\BookingDraft;
use App\Services\Booking\BookingDraftLine;
use App\Services\Booking\BookingService;
use App\Services\Firebase\FirebaseAccounts;
use App\Services\Payment\PaymentService;
use App\ValueObjects\DateRange;
use App\ValueObjects\Money;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Laravel\Fortify\Features;
use Laravel\Sanctum\Sanctum;
use Stancl\Tenancy\Events\TenantCreated;
use Stancl\Tenancy\TenantDatabaseManagers\SQLiteDatabaseManager;
use Stripe\StripeClient;
use Stripe\StripeObject;
use Stripe\Util\RequestOptions;
use Stripe\Util\Util;
use Tests\Support\FakeFirebaseAccounts;
use Tests\TestCase;

use function Pest\Laravel\actingAs;
use function Pest\Laravel\json;

/*
|--------------------------------------------------------------------------
| Test Case
|--------------------------------------------------------------------------
|
| The closure you provide to your test functions is always bound to a specific PHPUnit test
| case class. By default, that class is "PHPUnit\Framework\TestCase". Of course, you may
| need to change it using the "pest()" function to bind different classes or traits.
|
*/

pest()->extend(TestCase::class)
    ->use(RefreshDatabase::class)
    ->afterEach(fn () => cleanUpTenancy())
    ->in('Feature');

// No RefreshDatabase: these tests run against a real MariaDB server, on a
// database of their own that they set up and drop themselves.
pest()->extend(TestCase::class)->in('Concurrency');

/*
|--------------------------------------------------------------------------
| Expectations
|--------------------------------------------------------------------------
|
| When you're writing tests, you often need to check that values meet certain conditions. The
| "expect()" function gives you access to a set of "expectations" methods that you can use
| to assert different things. Of course, you may extend the Expectation API at any time.
|
*/

expect()->extend('toBeOne', function () {
    return $this->toBe(1);
});

/*
|--------------------------------------------------------------------------
| Functions
|--------------------------------------------------------------------------
|
| While Pest is very powerful out-of-the-box, you may have some testing code specific to your
| project that you don't want to repeat in every file. Here you can also expose helpers as
| global functions to help you to reduce the number of lines of code in your test files.
|
*/

/**
 * Skip the current test unless the given Fortify feature is enabled.
 */
function skipUnlessFortifyHas(string $feature, ?string $message = null): void
{
    if (! Features::enabled($feature)) {
        TestCase::markTestSkipped($message ?? "Fortify feature [{$feature}] is not enabled.");
    }
}

/**
 * Put the agencies' disks (`public`, `uploads`) on the real S3 bucket, as
 * AGENCY_FILES_DRIVER=s3 does, or skip where no bucket answers: the host and
 * CI have none, the app container reaches the compose SeaweedFS.
 *
 * Tenants get random ids, so each test's files sit under a prefix of their own;
 * remove them with Storage::disk('s3')->deleteDirectory("tenant{id}").
 */
function useAgencyS3OrSkip(): void
{
    $s3 = config()->array('filesystems.disks.s3');
    $endpoint = $s3['endpoint'] ?? null;

    try {
        $reachable = is_string($endpoint) && $endpoint !== '' && Http::timeout(2)->get($endpoint)->successful();
    } catch (ConnectionException) {
        $reachable = false;
    }

    if (! $reachable) {
        TestCase::markTestSkipped('No S3 bucket is reachable here.');
    }

    config([
        'filesystems.disks.public' => $s3,
        'filesystems.disks.uploads' => [...$s3, 'driver' => 's3-via-app'],
        'tenancy.filesystem.root_override.public' => null,
        'tenancy.filesystem.root_override.uploads' => null,
    ]);

    Storage::forgetDisk(['public', 'uploads']);
}

/**
 * End tenancy and drop every tenant the test created, with its database.
 *
 * Runs after every Feature test. Safe when tenancy was never initialized and
 * when no tenant exists.
 */
function cleanUpTenancy(): void
{
    // End tenancy first so the tenant connection is purged; Windows cannot delete
    // an SQLite database file that is still open.
    tenancy()->end();

    // A tenant with users, billing history, a restore or transfer request
    // cannot be deleted (RESTRICT), so clear those first. Payments reference
    // invoices.
    CustomerTransfer::withTrashed()->forceDelete();
    SubscriptionPayment::withTrashed()->forceDelete();
    SubscriptionInvoice::withTrashed()->forceDelete();
    Subscription::withTrashed()->forceDelete();
    RestoreRequest::withTrashed()->forceDelete();
    User::withTrashed()->whereNotNull('tenant_id')->forceDelete();

    // Drops the tenant databases created during the test, and the storage
    // folder tenancy gave each one (uploads, logos), which nothing else removes.
    Tenant::withTrashed()->get()->each(function (Tenant $tenant): void {
        File::deleteDirectory(storage_path(config('tenancy.filesystem.suffix_base').$tenant->id));
        $tenant->forceDelete();
        ensureAgencyDatabaseIsGone($tenant);
    });
}

/**
 * Give the demo seeders and commands the sign-ins they read from the
 * environment, which has none here.
 */
function useDemoSignIns(): void
{
    config(['demo' => [
        'super_admin' => ['email' => 'owner@example.com', 'password' => 'Owner-password-1'],
        'passwords' => [
            'admin' => 'Admin-password-1',
            'manager' => 'Manager-password-1',
            'staff' => 'Staff-password-1',
            'customer' => 'Customer-password-1',
        ],
    ]]);
}

/**
 * Make sure a deleted agency's SQLite database file is really gone.
 *
 * stancl's delete swallows a failed unlink(), and on Windows unlink() fails
 * while anything has the file open: a connection PHP has not freed yet, or
 * another program reading the new file for a moment (a virus scan, a file
 * watcher). The file then stayed behind, and a later test failed on it: one
 * reusing the same id (the onboarding tests' "valencia") or a random id that
 * collided with it. So close every connection to the file, free PHP's
 * leftover objects and retry for up to a second; a file that still will not
 * go fails the test that left it, instead of a later one.
 */
function ensureAgencyDatabaseIsGone(Tenant $tenant): void
{
    $database = $tenant->database();

    if (! $database->manager() instanceof SQLiteDatabaseManager) {
        return;
    }

    $file = database_path($database->getName());

    for ($attempt = 1; file_exists($file) && $attempt <= 10; $attempt++) {
        foreach (DB::getConnections() as $name => $connection) {
            if ($connection->getDatabaseName() === $file) {
                DB::purge($name);
            }
        }

        gc_collect_cycles();

        if (! @unlink($file)) {
            usleep(100_000);
        }
    }

    if (file_exists($file)) {
        throw new RuntimeException("The agency database {$file} could not be deleted: something still has it open.");
    }
}

/**
 * An agency reachable at http://{id}.localhost, with a factory id so tests
 * stay parallel-safe.
 *
 * A read-only status gets a reason, as the super admin must give one. With a
 * tier, the agency also gets a live subscription on it.
 */
function tenantOnDomain(TenantStatus $status = TenantStatus::Active, ?PlanTier $tier = null): Tenant
{
    $tenant = Tenant::factory()
        ->state(fn (array $attributes): array => ['name' => Str::headline($attributes['id']).' Branch'])
        ->create([
            'status' => $status,
            'status_reason' => $status->isReadOnly() ? 'Subscription unpaid.' : null,
        ]);
    $tenant->domains()->create(['domain' => "{$tenant->id}.localhost"]);

    if ($tier !== null) {
        Subscription::factory()->for($tenant)->create(['tier' => $tier]);
    }

    return $tenant;
}

/**
 * An agency on its own domain whose database setup has not run, so it is
 * Provisioning with no database: TenantCreated is faked only while it is
 * made, so later jobs and events in the test run for real. With an error, its
 * setup failed with that error.
 */
function agencyBeingSetUp(?string $error = null): Tenant
{
    $tenant = Event::fakeFor(fn (): Tenant => tenantOnDomain(TenantStatus::Provisioning), [TenantCreated::class]);

    if ($error !== null) {
        $tenant->forceFill(['status_reason' => $error])->save();
    }

    return $tenant;
}

/**
 * Run the callback inside the tenant's context, then restore whichever
 * context was active before, including none, even when the callback throws.
 * The same switch the app's seeders and commands use (RunsInTenant).
 *
 * Tenant models must be created in here: outside tenancy their factories
 * write to the central database and fail on a missing table.
 *
 * @template TReturn
 *
 * @param  Closure(Tenant): TReturn  $callback
 * @return TReturn
 */
function withinTenant(Tenant $tenant, Closure $callback): mixed
{
    $runner = new class
    {
        use RunsInTenant {
            runInTenant as public;
        }
    };

    return $runner->runInTenant($tenant, $callback);
}

/**
 * Sign in on the web as a new user of the agency with the given role.
 */
function actingAsTenantUser(Tenant $tenant, Role $role = Role::Staff): User
{
    $user = User::factory()->role($role)->for($tenant)->create();

    actingAs($user);

    return $user;
}

/**
 * Sign in to the agency's customer API as one of its customers (a new one
 * unless given), as the app does: a token bound to that agency, never a web
 * session. Requests then go to http://{id}.localhost/api/v1/...
 */
function asCustomer(Tenant $tenant, ?User $customer = null): User
{
    $customer ??= User::factory()->role(Role::Customer)->for($tenant)->create();

    Sanctum::actingAs($customer, ['agency:'.$tenant->id]);

    return $customer;
}

/**
 * Call the agency's API as its app does, with a bearer token (none for the
 * sign-in endpoints): tenancy and the guards reset, as at a request's start.
 *
 * @param  array<string, mixed>  $body
 */
function callApi(Tenant $tenant, string $method, string $path, array $body = [], ?string $token = null): TestResponse
{
    tenancy()->end();
    app('auth')->forgetGuards();

    return json($method, "http://{$tenant->id}.localhost/api/v1/{$path}", $body, $token === null ? [] : ['Authorization' => "Bearer {$token}"]);
}

/**
 * Swap Firebase Authentication for an in-memory project the test controls.
 */
function fakeFirebase(): FakeFirebaseAccounts
{
    $firebase = new FakeFirebaseAccounts;

    app()->instance(FirebaseAccounts::class, $firebase);

    return $firebase;
}

/**
 * A seat on a published tour departing 1 December 2026 and back on the 12th,
 * with the given stock, at 499.00. Call inside the agency.
 */
function seatOnTour(int $stock = 20): Option
{
    $tour = Item::factory()->published()->create(['name' => 'Japan Discovery']);
    TourProfile::factory()->for($tour)->create(['departs_on' => '2026-12-01', 'returns_on' => '2026-12-12']);
    $seat = Option::factory()->for($tour)->create(['name' => 'Solo', 'price' => Money::parse('499.00', 'PHP')]);
    InventoryBatch::factory()->for($seat)->create(['quantity' => $stock]);

    return $seat;
}

/**
 * A stop at Tokyo on a new tour departing 1 December (seatOnTour()). Call
 * inside the agency.
 */
function tourStop(): ItineraryStop
{
    return ItineraryStop::factory()->create(['item_id' => seatOnTour()->item_id, 'location' => 'Tokyo']);
}

/**
 * An approved booking for the customer on the stop's tour, 1 to 12 December.
 * Call inside the agency.
 */
function approvedBookingOn(ItineraryStop $stop, User $customer, string $reference = 'DGTE-2026-0002'): Booking
{
    $booking = Booking::factory()->approved()->create(['customer_id' => $customer->id, 'reference' => $reference]);
    BookingLine::factory()->for($booking)->create([
        'option_id' => Option::query()->where('item_id', $stop->item_id)->firstOrFail()->id,
        'starts_on' => '2026-12-01',
        'ends_on' => '2026-12-12',
    ]);

    return $booking;
}

/**
 * A room for two adults on a published hotel with the given number of rooms,
 * at 199.00 a night. Call inside the agency.
 */
function bookableRoom(int $rooms = 2): Option
{
    $hotel = Item::factory()->hotel()->published()->create(['name' => 'Hotel Palwa']);
    HotelProfile::factory()->for($hotel)->create();
    $room = Option::factory()->nightly()->for($hotel)->create(['name' => 'Room 101', 'price' => Money::parse('199.00', 'PHP')]);
    InventoryBatch::factory()->for($room)->create(['quantity' => $rooms]);

    return $room;
}

/**
 * An e-visa on a published visa item, at 450.00. Call inside the agency.
 */
function bookableVisa(): Option
{
    return Option::factory()->unlimited()->for(Item::factory()->visa()->published()->create(['name' => 'Japan e-Visa']))->create(['price' => Money::parse('450.00', 'PHP')]);
}

/**
 * Book the lines for the customer through BookingService, inside the agency.
 *
 * @param  list<BookingDraftLine>  $lines
 */
function bookFor(User $customer, array $lines): Booking
{
    return app(BookingService::class)->create(new BookingDraft($customer, $lines));
}

/**
 * Record a cash payment of the decimal amount by the staff member, inside the agency.
 */
function takeCash(Tenant $tenant, Booking $booking, string $amount, User $staff): Payment
{
    return withinTenant($tenant, fn (): Payment => app(PaymentService::class)->recordByStaff(
        $booking,
        Money::parse($amount, 'PHP'),
        PaymentMethod::Cash,
        now(),
        $staff,
    ));
}

/**
 * A stay from one Y-m-d date to another.
 */
function stay(string $startsOn, string $endsOn): DateRange
{
    return DateRange::of($startsOn, $endsOn);
}

/**
 * Stripe's answer listing an invoice's payment, made through the
 * PaymentIntent, for fakeStripe().
 *
 * @return array<string, array<string, mixed>>
 */
function invoicePaidThrough(string $paymentIntentId): array
{
    return ['GET /v1/invoice_payments' => ['object' => 'list', 'data' => [
        ['id' => 'inpay_1', 'object' => 'invoice_payment', 'status' => 'paid', 'payment' => ['type' => 'payment_intent', 'payment_intent' => $paymentIntentId]],
    ]]];
}

/**
 * Answer the app's Stripe calls for this test instead of Stripe: Cashier's
 * client comes from the container, which is rebuilt for every test, so
 * nothing carries over. Answers are keyed "METHOD /v1/path", as an array or
 * a closure given the request's params; a call with no answer fails the test.
 *
 * Returns every call made, in order, as [method, path, params, idempotency key].
 *
 * @param  array<string, array<string, mixed>|Closure(array<string, mixed>): array<string, mixed>>  $answers
 * @return ArrayObject<int, array{0: string, 1: string, 2: array<string, mixed>, 3: string|null}>
 */
function fakeStripe(array $answers = []): ArrayObject
{
    /** @var ArrayObject<int, array{0: string, 1: string, 2: array<string, mixed>, 3: string|null}> $sent */
    $sent = new ArrayObject;

    $client = new class(['api_key' => 'sk_test_fake'], $answers, $sent) extends StripeClient
    {
        /**
         * @param  array<string, mixed>  $config
         * @param  array<string, array<string, mixed>|Closure(array<string, mixed>): array<string, mixed>>  $answers
         * @param  ArrayObject<int, array{0: string, 1: string, 2: array<string, mixed>, 3: string|null}>  $sent
         */
        public function __construct(array $config, private array $answers, private ArrayObject $sent)
        {
            parent::__construct($config);
        }

        /**
         * @param  'delete'|'get'|'post'  $method
         * @param  string  $path
         * @param  array<string, mixed>|null  $params
         * @param  array<string, mixed>|RequestOptions|null  $opts
         */
        public function request($method, $path, $params, $opts): StripeObject
        {
            $params ??= [];
            $key = strtoupper($method).' '.$path;
            $idempotencyKey = is_array($opts) ? ($opts['idempotency_key'] ?? null) : null;
            $this->sent->append([$key, $path, $params, is_string($idempotencyKey) ? $idempotencyKey : null]);

            $answer = $this->answers[$key] ?? throw new RuntimeException("Unexpected Stripe call: {$key}");

            return Util::convertToStripeObject($answer instanceof Closure ? $answer($params) : $answer, []);
        }
    };

    app()->bind(StripeClient::class, fn (): StripeClient => $client);

    return $sent;
}
