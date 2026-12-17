<?php

namespace App\Providers;

use App\Enums\PlanFeature;
use App\Models\Booking;
use App\Models\ChatRequest;
use App\Models\CustomerTransfer;
use App\Models\InventoryBatch;
use App\Models\Item;
use App\Models\Media;
use App\Models\Option;
use App\Models\Passkey;
use App\Models\Payment;
use App\Models\PersonalAccessToken;
use App\Models\PlanFeatureSetting;
use App\Models\Refund;
use App\Models\RestoreRequest;
use App\Models\Review;
use App\Models\Settings;
use App\Models\Subscription;
use App\Models\SubscriptionInvoice;
use App\Models\SubscriptionPayment;
use App\Models\SubscriptionPlan;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Firebase\FirebaseAccounts;
use App\Services\Firebase\KreaitFirebaseAccounts;
use App\Services\Plans\PlanFeatureMatrix;
use App\Services\Storage\ImageKitAdapter;
use Carbon\CarbonImmutable;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Filesystem\FilesystemAdapter;
use Illuminate\Filesystem\FilesystemManager;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Blade;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\ServiceProvider;
use Illuminate\Validation\Rules\Password;
use Kreait\Firebase\Contract\Auth as FirebaseAuth;
use Laravel\Cashier\Cashier;
use Laravel\Passkeys\Passkeys;
use Laravel\Sanctum\Sanctum;
use League\Flysystem\Filesystem as Flysystem;
use Livewire\Blaze\Blaze;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        // Scoped, so the feature overrides are read once per request or job.
        $this->app->scoped(PlanFeatureMatrix::class);

        // Cashier's routes would answer on every agency's domain, and its
        // webhook accepts unsigned events while no secret is set. The app's
        // own webhook replaces it (routes/api.php); nothing here uses
        // Cashier's subscriptions, so its payment page is not needed either.
        Cashier::ignoreRoutes();

        // Every Firebase call goes through this gateway; the SDK is built on
        // first use, so an environment with no credentials still boots.
        $this->app->singleton(FirebaseAccounts::class, fn (Application $app): FirebaseAccounts => new KreaitFirebaseAccounts(
            fn (): FirebaseAuth => $app->make(FirebaseAuth::class),
        ));
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        $this->configureDefaults();
        $this->configureStorageDrivers();
        $this->configureCentralAuthModels();
        $this->configureNobodyGuard();
        $this->configureMorphMap();
        $this->configurePlanFeatureGates();
        $this->configureComponentCompilation();
        $this->configureApiRateLimiting();
    }

    /**
     * The guard nobody is signed in to (config/auth.php), for running a
     * scheduled job by hand as the scheduler would (ScheduledJobRunner).
     */
    protected function configureNobodyGuard(): void
    {
        Auth::viaRequest('nobody', fn (): null => null);
    }

    /**
     * The customer API's rate limits (CU-1): signing in and signing up by the
     * caller's address, everything else by the signed-in customer.
     */
    protected function configureApiRateLimiting(): void
    {
        RateLimiter::for('api-auth', fn (Request $request): Limit => Limit::perMinute(10)->by('api-auth|'.$request->ip()));

        RateLimiter::for('api', fn (Request $request): Limit => Limit::perMinute(60)->by(
            $request->user() instanceof User ? 'api|user:'.$request->user()->id : 'api|ip:'.$request->ip(),
        ));
    }

    /**
     * Compile the app's own anonymous Blade components with Blaze, as Flux's
     * already are. Every signed-in page renders the navigation twice (desktop
     * and mobile drawer), a dozen links each; compiled, the dashboard served
     * about 6% more requests a second under a CPU-bound load (TA-35). The
     * notification bell is a Livewire component, not a Blade one, so Blaze
     * leaves it alone.
     */
    protected function configureComponentCompilation(): void
    {
        Blaze::optimize()
            ->in(resource_path('views/components'))
            ->in(resource_path('views/components/⚡notification-bell.blade.php'), compile: false);
    }

    /**
     * Register the ways code asks whether the current agency's tier includes a
     * feature, besides the `feature` route middleware. All of them defer to
     * Tenant::hasFeature(), so the answer is the same everywhere.
     *
     * The ability is for policies: `$user->can('use-feature', PlanFeature::Reviews)`.
     * The directive is for views: `@feature(PlanFeature::Reviews) … @endfeature`.
     * Outside an agency there is no tier, so both say no.
     */
    protected function configurePlanFeatureGates(): void
    {
        // The user is not consulted: a feature belongs to the agency's plan,
        // so everyone acting within the agency has it or nobody does.
        Gate::define('use-feature', fn (?User $_user, PlanFeature $feature): bool => $this->currentTenantHas($feature));

        Blade::if('feature', fn (PlanFeature $feature): bool => $this->currentTenantHas($feature));
    }

    /**
     * Determine if the agency of the current request has the feature.
     */
    private function currentTenantHas(PlanFeature $feature): bool
    {
        $tenant = tenant();

        return $tenant instanceof Tenant && $tenant->hasFeature($feature);
    }

    /**
     * Store polymorphic types, such as an audit event's subject, under short
     * aliases rather than class names, so renaming a class never strands rows.
     *
     * Enforced: storing a model without an alias throws, so a new audit
     * subject must be added here before it can be recorded.
     */
    protected function configureMorphMap(): void
    {
        Relation::enforceMorphMap([
            'booking' => Booking::class,
            'chat_request' => ChatRequest::class,
            'customer_transfer' => CustomerTransfer::class,
            'inventory_batch' => InventoryBatch::class,
            'item' => Item::class,
            'media' => Media::class,
            'option' => Option::class,
            'payment' => Payment::class,
            'plan_feature' => PlanFeatureSetting::class,
            'refund' => Refund::class,
            'restore_request' => RestoreRequest::class,
            'review' => Review::class,
            'settings' => Settings::class,
            'subscription' => Subscription::class,
            'subscription_invoice' => SubscriptionInvoice::class,
            'subscription_payment' => SubscriptionPayment::class,
            'subscription_plan' => SubscriptionPlan::class,
            'tenant' => Tenant::class,
            'user' => User::class,
        ]);
    }

    /**
     * Point the auth-related models at app-level subclasses that are pinned to the
     * central connection. Without this they would resolve against whichever tenant
     * database is active, where these tables do not exist.
     */
    protected function configureCentralAuthModels(): void
    {
        Passkeys::usePasskeyModel(Passkey::class);
        Sanctum::usePersonalAccessTokenModel(PersonalAccessToken::class);
    }

    /**
     * Configure default behaviors for production-ready applications.
     */
    protected function configureDefaults(): void
    {
        Date::use(CarbonImmutable::class);

        // An N+1 query fails in development and in the tests (TA-35), where
        // it can still be fixed with an eager load; production only loads.
        Model::preventLazyLoading(! app()->isProduction());

        DB::prohibitDestructiveCommands(
            app()->isProduction(),
        );

        Password::defaults(fn (): ?Password => app()->isProduction()
            ? Password::min(12)
                ->mixedCase()
                ->letters()
                ->numbers()
                ->symbols()
                ->uncompromised()
            : null,
        );
    }

    /**
     * Register the app's own storage drivers.
     *
     * `s3-via-app`: S3 under another name, for Livewire's temporary uploads
     * (the `uploads` disk). Livewire sends files straight from the browser to
     * the bucket only for a driver named `s3`; under this name they still go
     * through the app, and land where every node can read them.
     *
     * `imagekit`: agencies' public files on ImageKit (ImageKitAdapter), when
     * AGENCY_MEDIA_DRIVER=imagekit.
     */
    protected function configureStorageDrivers(): void
    {
        Storage::extend('s3-via-app', fn (Application $app, array $config): Filesystem => $app->make(FilesystemManager::class)->createS3Driver($config));

        Storage::extend('imagekit', function (Application $app, array $config): Filesystem {
            $adapter = new ImageKitAdapter(
                (string) ($config['private_key'] ?? ''),
                (string) ($config['url'] ?? ''),
                (string) ($config['root'] ?? ''),
            );

            return new FilesystemAdapter(new Flysystem($adapter, $config), $adapter, $config);
        });
    }
}
