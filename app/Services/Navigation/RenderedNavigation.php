<?php

namespace App\Services\Navigation;

use App\Models\Tenant;
use App\Models\User;
use App\Services\Plans\PlanFeatureMatrix;
use Illuminate\Support\Facades\Cache;

/**
 * The navigation's finished markup for one request: the top bar and the
 * mobile drawer, which every signed-in page renders.
 *
 * Building and drawing the menu was the costliest part of a signed-in page
 * under load (TA-35), and it is the same for every view of the same page by
 * the same user, so the markup is cached by exactly what decides it: the
 * user and their role, the agency with its status and plan (every policy the
 * menu asks reads only those), the plan features, the page (which link is
 * current), the host and language its links and labels carry, and the counts
 * beside its sections, which are still asked on every request. Any change to
 * one of them is a new key, so a cached menu is never out of date; entries
 * expire after a while so old variants do not pile up.
 */
class RenderedNavigation
{
    /**
     * Bump to drop every cached menu, such as after changing its markup in a
     * way the key cannot see.
     */
    private const VERSION = 1;

    /**
     * How long a cached menu is kept, in seconds.
     */
    private const TTL = 600;

    public function __construct(
        private NavigationMenu $menu,
        private PlanFeatureMatrix $features,
    ) {}

    /**
     * Get the top bar's markup and, for a signed-in user, the mobile drawer's.
     *
     * @return array{bar: string, drawer: string}
     */
    public function for(?User $user, bool $tenantContext, string $homeRoute): array
    {
        if ($user === null) {
            return $this->render(null, $tenantContext, $homeRoute);
        }

        return Cache::remember(
            $this->key($user, $tenantContext, $homeRoute),
            self::TTL,
            fn (): array => $this->render($user, $tenantContext, $homeRoute),
        );
    }

    /**
     * Build the menu and draw both navigations.
     *
     * @return array{bar: string, drawer: string}
     */
    private function render(?User $user, bool $tenantContext, string $homeRoute): array
    {
        $sections = $this->menu->for($user, $tenantContext);

        return [
            'bar' => view('partials.navigation-bar', ['sections' => $sections])->render(),
            'drawer' => $user === null ? '' : view('partials.navigation-drawer', ['sections' => $sections, 'homeRoute' => $homeRoute])->render(),
        ];
    }

    /**
     * Get the cache key for everything that decides the user's menu.
     */
    private function key(User $user, bool $tenantContext, string $homeRoute): string
    {
        $tenant = $tenantContext ? tenant() : null;

        return 'navigation:'.md5(serialize([
            self::VERSION,
            $user->id,
            $user->role->value,
            $user->tenant_id,
            $tenantContext,
            $tenant instanceof Tenant ? [$tenant->id, $tenant->status->value, $tenant->currentTier()?->value] : null,
            $tenant instanceof Tenant ? array_map(fn ($tier) => $tier->value, $this->features->minimumTiers()) : null,
            request()->route()?->getName(),
            request()->getSchemeAndHttpHost(),
            app()->getLocale(),
            $homeRoute,
            $this->menu->counts($user, $tenantContext),
        ]));
    }
}
