<?php

namespace App\Services\Demo;

use App\Concerns\RunsInTenant;
use App\Enums\BillingInterval;
use App\Enums\ItemStatus;
use App\Enums\ItemType;
use App\Enums\Role;
use App\Enums\SubscriptionStatus;
use App\Enums\TenantStatus;
use App\Models\Item;
use App\Models\Media;
use App\Models\Subscription;
use App\Models\Tenant;
use App\Models\User;
use Database\Seeders\Demo\DemoAgencies;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;

/**
 * Reads the seeded demo back from the databases and says whether it is what
 * it should be (`demo:check`): counts, plans, sign-ins, pictures, and that no
 * agency holds another's people or a row whose parent is gone.
 *
 * @phpstan-import-type DemoAgency from DemoAgencies
 *
 * @phpstan-type Finding array{where: string, what: string, found: string, ok: bool}
 */
class DemoCheck
{
    use RunsInTenant;

    /**
     * How many pictures each tour and hotel shows, at least.
     */
    private const PICTURES = 3;

    /**
     * Each agency table that points at another of its own, and where.
     */
    private const PARENTS = [
        ['tour_profiles', 'item_id', 'items'],
        ['visa_profiles', 'item_id', 'items'],
        ['hotel_profiles', 'item_id', 'items'],
        ['itinerary_stops', 'item_id', 'items'],
        ['media', 'item_id', 'items'],
        ['options', 'item_id', 'items'],
        ['inventory_batches', 'option_id', 'options'],
        ['booking_lines', 'booking_id', 'bookings'],
        ['booking_lines', 'option_id', 'options'],
        ['inventory_allocations', 'booking_line_id', 'booking_lines'],
        ['payments', 'booking_id', 'bookings'],
        ['refunds', 'booking_id', 'bookings'],
        ['reviews', 'booking_id', 'bookings'],
        ['reviews', 'item_id', 'items'],
        ['check_ins', 'booking_id', 'bookings'],
        ['wishlist_items', 'item_id', 'items'],
    ];

    /**
     * Each agency column that holds one of its customers, and each that holds
     * one of its team.
     */
    private const CUSTOMER_COLUMNS = [['bookings', 'customer_id'], ['reviews', 'customer_id'], ['check_ins', 'customer_id'], ['wishlist_items', 'customer_id']];

    private const TEAM_COLUMNS = [['items', 'created_by'], ['items', 'approved_by'], ['options', 'created_by'], ['inventory_batches', 'added_by'], ['payments', 'recorded_by'], ['bookings', 'approved_by']];

    /**
     * Check the platform, then each demo agency.
     *
     * @return list<Finding>
     */
    public function run(): array
    {
        $agencies = DemoAgencies::all();
        $findings = $this->checkPlatform($agencies);

        foreach ($agencies as $agency) {
            $tenant = Tenant::query()->find($agency['id']);

            if (! $tenant instanceof Tenant) {
                $findings[] = $this->finding($agency['id'], 'The agency exists', 'missing', false);

                continue;
            }

            $findings = [...$findings, ...$this->checkAgency($tenant, $agency)];
        }

        return $findings;
    }

    /**
     * @param  list<DemoAgency>  $agencies
     * @return list<Finding>
     */
    private function checkPlatform(array $agencies): array
    {
        $ids = Tenant::withTrashed()->orderBy('id')->pluck('id')->all();
        $superAdmin = User::query()->where('role', Role::SuperAdmin)->where('email', config('demo.super_admin.email'))->first();
        $superAdmins = User::query()->where('role', Role::SuperAdmin)->count();
        $homeless = User::withTrashed()->whereNull('tenant_id')->whereNot('role', Role::SuperAdmin)->count();

        return [
            $this->finding('Platform', 'Only the three demo agencies', implode(', ', $ids), $ids === collect($agencies)->pluck('id')->sort()->values()->all()),
            $this->finding('Platform', 'Super admin, in no agency', (string) $superAdmins, $superAdmins === 1 && $superAdmin !== null && $superAdmin->tenant_id === null && $superAdmin->is_active),
            $this->finding('Platform', 'Super admin\'s given password works', ...$this->signsIn($superAdmin === null ? [] : [$superAdmin])),
            $this->finding('Platform', 'Accounts with no agency', (string) $homeless, $homeless === 0),
        ];
    }

    /**
     * @param  DemoAgency  $agency
     * @return list<Finding>
     */
    private function checkAgency(Tenant $tenant, array $agency): array
    {
        $where = $agency['locality'];
        $subscription = $tenant->liveSubscription()->first();
        $customers = $tenant->customers()->get();
        $team = $tenant->staff()->get();

        return [
            $this->finding($where, 'Address', $tenant->domains()->pluck('domain')->implode(', '), $tenant->domains()->count() === 1),
            $this->finding($where, 'Status', $tenant->status->label(), $tenant->status === TenantStatus::Active),
            $this->finding($where, "{$agency['plan']} plan, active", $subscription === null ? 'none' : "{$subscription->plan_name}, {$subscription->status->label()}", $subscription?->plan_name === $agency['plan'] && $subscription->status === SubscriptionStatus::Active),
            $this->finding($where, 'One year long', $subscription === null ? 'none' : $this->periodOf($subscription), $subscription !== null && $this->lastsAYear($subscription)),
            $this->finding($where, 'Admin, managers, staff', $team->countBy(fn (User $member): string => $member->role->label())->map(fn (int $count, string $role): string => "{$count} {$role}")->implode(', '), $team->count() === count($agency['team'])),
            $this->finding($where, 'Customers, 15 or more', (string) $customers->count(), $customers->count() >= 15),
            $this->finding($where, 'Accounts whose password works', ...$this->signsIn([...$team->all(), ...$customers->all()])),
            ...$this->runInTenant($tenant, fn (): array => $this->checkRecords($where, $team, $customers)),
        ];
    }

    /**
     * Check what is in the agency's own database. Called inside the agency.
     *
     * @param  Collection<int, User>  $team
     * @param  Collection<int, User>  $customers
     * @return list<Finding>
     */
    private function checkRecords(string $where, Collection $team, Collection $customers): array
    {
        $findings = [];

        foreach (ItemType::cases() as $type) {
            $onSale = Item::query()->where('item_type', $type)->where('item_status', ItemStatus::Published)->count();
            $findings[] = $this->finding($where, "{$type->label()} listings on sale, exactly 10", (string) $onSale, $onSale === 10 && Item::withTrashed()->where('item_type', $type)->count() === 10);
        }

        [$pictured, $visas] = Item::query()->with(['featuredMedia', 'media'])->get()->partition(fn (Item $item): bool => $item->item_type->needsFeaturedImage());
        $shown = $pictured->filter(fn (Item $item): bool => $item->featuredMedia !== null && $item->media->count() >= self::PICTURES
            && $item->media->every(fn (Media $media): bool => Storage::disk(Media::DISK)->exists($media->path)));
        $visaPictures = $visas->sum(fn (Item $item): int => $item->media->count());
        $bookings = DB::table('bookings')->count();
        $orphans = array_sum(array_map(fn (array $link): int => $this->withoutParent(...$link), self::PARENTS));
        $strangers = array_sum([
            ...array_map(fn (array $column): int => $this->heldByOthers($column, $customers), self::CUSTOMER_COLUMNS),
            ...array_map(fn (array $column): int => $this->heldByOthers($column, $team), self::TEAM_COLUMNS),
        ]);

        return [
            ...$findings,
            $this->finding($where, 'Tours and hotels with '.self::PICTURES.' or more stored pictures', "{$shown->count()} of {$pictured->count()}", $pictured->isNotEmpty() && $shown->count() === $pictured->count()),
            $this->finding($where, 'Visa pictures', (string) $visaPictures, $visaPictures === 0),
            $this->finding($where, 'Bookings, payments, reviews', "{$bookings}, ".DB::table('payments')->count().', '.DB::table('reviews')->count(), $bookings > 0),
            $this->finding($where, 'Rows whose parent is gone', (string) $orphans, $orphans === 0),
            $this->finding($where, 'Rows naming another agency\'s people', (string) $strangers, $strangers === 0),
        ];
    }

    /**
     * Count the rows whose parent row is gone.
     */
    private function withoutParent(string $table, string $column, string $parent): int
    {
        return DB::table($table)
            ->whereNotNull($column)
            ->whereNotExists(fn (Builder $query): Builder => $query->from("{$parent} as parent")->whereColumn('parent.id', "{$table}.{$column}"))
            ->count();
    }

    /**
     * Count the rows whose column names someone who is not one of the people.
     *
     * @param  array{string, string}  $column
     * @param  Collection<int, User>  $people
     */
    private function heldByOthers(array $column, Collection $people): int
    {
        return DB::table($column[0])->whereNotNull($column[1])->whereNotIn($column[1], $people->pluck('id'))->count();
    }

    /**
     * Get how many of the accounts are active and take their role's password,
     * and whether that is all of them.
     *
     * @param  array<int, User>  $accounts
     * @return array{string, bool}
     */
    private function signsIn(array $accounts): array
    {
        $working = array_filter($accounts, fn (User $account): bool => $account->is_active && Hash::check(DemoAgencies::passwordFor($account->role), $account->password));

        return [count($working).' of '.count($accounts), $accounts !== [] && count($working) === count($accounts)];
    }

    private function lastsAYear(Subscription $subscription): bool
    {
        return $subscription->interval === BillingInterval::Annual
            && $subscription->current_period_end_on->copy()->addDay()->equalTo($subscription->current_period_start_on->copy()->addYearNoOverflow());
    }

    private function periodOf(Subscription $subscription): string
    {
        return $subscription->current_period_start_on->toDateString().' to '.$subscription->current_period_end_on->toDateString();
    }

    /**
     * @return Finding
     */
    private function finding(string $where, string $what, string $found, bool $ok): array
    {
        return ['where' => $where, 'what' => $what, 'found' => $found, 'ok' => $ok];
    }
}
