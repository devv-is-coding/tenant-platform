<?php

namespace Database\Seeders\Demo;

use App\Concerns\RunsInTenant;
use App\Enums\Role;
use App\Models\Tenant;
use App\Models\User;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Closure;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Date;
use LogicException;

/**
 * What the demo seeders that work inside an agency share.
 *
 * They go through the same actions and services as the app, so the plan's
 * features, the approval steps, the stock and the audit log are all as real
 * use would leave them. Those act as somebody, at a moment: as() sets both,
 * and is the only thing here a person at the screen could not do.
 *
 * @phpstan-import-type DemoAgency from DemoAgencies
 */
abstract class DemoAgencySeeder extends Seeder
{
    use RunsInTenant;

    /**
     * How long ago the agencies opened, listed, and so on: the demo has a
     * past, while each subscription starts on the day it is seeded.
     */
    protected const OPENED_DAYS_AGO = 90;

    protected const LISTED_DAYS_AGO = 80;

    /**
     * Run the callback inside each demo agency, with its own data.
     *
     * @param  Closure(Tenant, DemoAgency): void  $callback
     */
    protected function inEachDemoAgency(Closure $callback): void
    {
        foreach (DemoAgencies::all() as $agency) {
            $tenant = Tenant::query()->findOrFail($agency['id']);

            $this->runInTenant($tenant, fn () => $callback($tenant, $agency));
        }
    }

    /**
     * Run the callback signed in as the user, as of the given moment.
     *
     * @template TResult
     *
     * @param  Closure(): TResult  $callback
     * @return TResult
     */
    protected function as(User $user, CarbonInterface $moment, Closure $callback): mixed
    {
        Auth::setUser($user);
        Date::setTestNow($moment);

        try {
            return $callback();
        } finally {
            Date::setTestNow();
            Auth::forgetUser();
        }
    }

    /**
     * Get a moment so many days from today (negative for the past), in
     * Manila's working day.
     */
    protected function daysFromToday(int $days, int $hour = 10): CarbonImmutable
    {
        return CarbonImmutable::today('Asia/Manila')->addDays($days)->setTime($hour, 0)->utc();
    }

    /**
     * Get the agency's team members of a role, in the order they joined.
     *
     * @return list<User>
     */
    protected function team(Tenant $tenant, Role $role): array
    {
        $team = array_values(User::query()->whereBelongsTo($tenant)->where('role', $role)->orderBy('id')->get()->all());

        return $team !== [] ? $team : throw new LogicException("[{$tenant->id}] has no {$role->name}; run TenantEmployeeSeeder first.");
    }
}
