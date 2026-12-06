<?php

use App\Enums\AvailabilityMode;
use App\Enums\ItemType;
use App\Models\Option;
use App\Models\Payment;
use App\Models\Refund;
use App\Models\Tenant;
use App\Services\Inventory\AvailabilityService;
use App\ValueObjects\DateRange;
use App\ValueObjects\Money;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Title;
use Livewire\Attributes\Url;
use Livewire\Component;

/*
| The agency's income and how full its stock is, for its Admin on a plan with
| analytics (CP-15, capstone admin `analytics/income`, `analytics/slots`).
|
| Income: what came in (payments that count as paid, on the day they were
| paid) and what went back (refunds whose money has gone, on the day they were
| processed), in the agency's currency, by day, week, month or year.
|
| Usage: for each option with stock, how much of it bookings hold. Rooms count
| room-nights over the next 30 nights; seats count the tour's departure, as the
| booking desk does (AvailabilityService::usageOf). Visas never run out, so
| they are left out.
|
| The route is plan-gated and TenantPolicy::viewAgencyAnalytics is checked on
| every read. A closed agency's money is hidden: its income is not even sent to
| the browser.
*/
new #[Title('Income & usage')] class extends Component {
    /**
     * How many nights ahead a room's usage counts.
     */
    private const NIGHTS_AHEAD = 30;

    /**
     * How income is grouped: day, week, month or year.
     */
    #[Url(except: 'month')]
    public string $period = 'month';

    /**
     * An ItemType value, or empty for every kind of listing.
     */
    #[Url(except: '')]
    public string $type = '';

    /**
     * Mount the component.
     */
    public function mount(): void
    {
        $this->authorize('viewAgencyAnalytics', $this->currentAgency());
    }

    /**
     * Get the agency of the current request, once its Admin may see it.
     */
    #[Computed]
    public function agency(): Tenant
    {
        $agency = $this->currentAgency();
        $this->authorize('viewAgencyAnalytics', $agency);

        return $agency;
    }

    /**
     * Determine if the agency's money is hidden, as it is while Closed.
     */
    #[Computed]
    public function hidesMoney(): bool
    {
        return $this->agency->status->hidesCustomersAndMoney();
    }

    /**
     * Get the ways income can be grouped, by key.
     *
     * @return array<string, string>
     */
    #[Computed]
    public function periods(): array
    {
        return [
            'day' => __('Last 30 days'),
            'week' => __('Last 12 weeks'),
            'month' => __('Last 12 months'),
            'year' => __('Last 5 years'),
        ];
    }

    /**
     * Get the money in and out over the chosen period, bucket by bucket,
     * oldest first, in the agency's currency.
     *
     * @return array{currency: string, labels: list<string>, received: list<int>, refunded: list<int>, total_received: Money, total_refunded: Money}
     */
    #[Computed]
    public function income(): array
    {
        $currency = $this->agency->currency ?? 'PHP';
        $buckets = $this->buckets();
        $since = array_key_first($buckets);

        $received = $this->bucketed(
            Payment::query()->countingAsPaid()->where('currency', $currency)->where('paid_at', '>=', $since),
            'paid_at',
            $buckets,
        );
        $refunded = $this->bucketed(
            Refund::query()->countingAsRefunded()->where('currency', $currency)->where('processed_at', '>=', $since),
            'processed_at',
            $buckets,
        );

        return [
            'currency' => $currency,
            'labels' => array_values($buckets),
            'received' => array_values($received),
            'refunded' => array_values($refunded),
            'total_received' => Money::ofMinor(array_sum($received), $currency),
            'total_refunded' => Money::ofMinor(array_sum($refunded), $currency),
        ];
    }

    /**
     * Get the income chart's settings for the barChart component, amounts in
     * the currency's major unit.
     *
     * @return array<string, mixed>
     */
    #[Computed]
    public function incomeChart(): array
    {
        $income = $this->income;
        $toMajor = fn (int $minor): float => $minor / 10 ** Money::minorDigitsOf($income['currency']);

        return [
            'labels' => $income['labels'],
            'datasets' => [
                ['label' => __('Received'), 'data' => array_map($toMajor, $income['received']), 'color' => '--color-accent'],
                ['label' => __('Refunded'), 'data' => array_map($toMajor, $income['refunded']), 'color' => '--color-zinc-400'],
            ],
            'format' => 'money',
            'currency' => $income['currency'],
        ];
    }

    /**
     * Get how full each option with stock is, fullest first.
     *
     * @return list<array{option: Option, held: int, capacity: int, percent: int}>
     */
    #[Computed]
    public function usage(): array
    {
        $this->authorize('viewAgencyAnalytics', $this->agency);

        $availability = app(AvailabilityService::class);
        $today = CarbonImmutable::today();
        $nights = DateRange::of($today, $today->addDays(self::NIGHTS_AHEAD));

        return Option::query()
            ->with('item.tourProfile')
            ->where('is_active', true)
            ->where('availability_mode', '!=', AvailabilityMode::Unlimited)
            ->whereHas('item', fn (Builder $query) => $query->when(ItemType::tryFrom((int) $this->type), fn (Builder $query, ItemType $type) => $query->where('item_type', $type)))
            ->get()
            ->map(fn (Option $option): ?array => ($usage = $availability->usageOf($option, $nights)) === null || $usage['capacity'] <= 0 ? null : [
                'option' => $option,
                'held' => $usage['held'],
                'capacity' => $usage['capacity'],
                'percent' => (int) round($usage['held'] / $usage['capacity'] * 100),
            ])
            ->filter()
            ->sortBy([['percent', 'desc'], ['option.item.name', 'asc']])
            ->values()
            ->all();
    }

    /**
     * Get the usage chart's settings for the barChart component: the ten
     * fullest options.
     *
     * @return array<string, mixed>
     */
    #[Computed]
    public function usageChart(): array
    {
        $rows = array_slice($this->usage, 0, 10);
        $percents = array_column($rows, 'percent');

        return [
            'labels' => array_map(fn (array $row): string => ($row['option']->item->name ?? '').' · '.$row['option']->name, $rows),
            'datasets' => [['label' => __('Used'), 'data' => $percents, 'color' => '--color-accent']],
            'format' => 'percent',
            'horizontal' => true,
            'max' => max([100, ...$percents]),
        ];
    }

    /**
     * Get the period's buckets, oldest first: each one's first moment, as
     * Y-m-d H:i:s, and its label.
     *
     * @return non-empty-array<string, string>
     */
    private function buckets(): array
    {
        [$unit, $count, $label] = match ($this->period) {
            'day' => ['day', 30, 'M j'],
            'week' => ['week', 12, 'M j'],
            'year' => ['year', 5, 'Y'],
            default => ['month', 12, 'M Y'],
        };

        $bucket = CarbonImmutable::now()->startOf($unit)->sub($count - 1, $unit);
        $buckets = [];

        foreach (range(1, $count) as $ignored) {
            $buckets[$bucket->toDateTimeString()] = $bucket->translatedFormat($label);
            $bucket = $bucket->add(1, $unit);
        }

        return $buckets;
    }

    /**
     * Sum the query's amounts into the buckets, day by day.
     *
     * @param  Builder<Payment>|Builder<Refund>  $query
     * @param  non-empty-array<string, string>  $buckets
     * @return array<string, int> minor units, keyed as the buckets are
     */
    private function bucketed(Builder $query, string $column, array $buckets): array
    {
        $this->authorize('viewAgencyAnalytics', $this->agency);

        $sums = array_fill_keys(array_keys($buckets), 0);
        $starts = array_reverse(array_keys($buckets));

        $byDay = $query->groupByRaw("DATE({$column})")
            ->selectRaw("DATE({$column}) as day, SUM(amount_minor) as minor")
            ->pluck('minor', 'day');

        foreach ($byDay as $day => $minor) {
            $date = CarbonImmutable::parse((string) $day)->toDateTimeString();

            foreach ($starts as $start) {
                if ($date >= $start) {
                    $sums[$start] += (int) $minor;

                    break;
                }
            }
        }

        return $sums;
    }

    /**
     * Get the agency of the current request.
     */
    private function currentAgency(): Tenant
    {
        $agency = tenant();

        abort_unless($agency instanceof Tenant, 404);

        return $agency;
    }
}; ?>

<div class="flex flex-col gap-8">
    <div>
        <flux:heading size="xl" level="1">{{ __('Income & usage') }}</flux:heading>
        <flux:text class="mt-1">{{ __('What came in and went back over time, and how full each option is.') }}</flux:text>
    </div>

    <section class="flex flex-col gap-4">
        <div class="flex flex-wrap items-end justify-between gap-4">
            <flux:heading size="lg" level="2">{{ __('Income') }}</flux:heading>

            <flux:select wire:model.live="period" :aria-label="__('Group income by')" class="sm:max-w-56">
                @foreach ($this->periods as $key => $label)
                    <flux:select.option :value="$key">{{ $label }}</flux:select.option>
                @endforeach
            </flux:select>
        </div>

        <flux:card class="flex flex-col gap-4">
            @if ($this->hidesMoney)
                <flux:text data-test="income-hidden">{{ __('Income is hidden while the agency is closed.') }}</flux:text>
            @else
                <dl class="grid grid-cols-3 gap-3" data-test="income-totals">
                    <div>
                        <dt class="text-sm text-zinc-500 dark:text-zinc-400">{{ __('Received') }}</dt>
                        <dd class="font-medium tabular-nums">{{ $this->income['total_received']->format() }}</dd>
                    </div>
                    <div>
                        <dt class="text-sm text-zinc-500 dark:text-zinc-400">{{ __('Refunded') }}</dt>
                        <dd class="font-medium tabular-nums">{{ $this->income['total_refunded']->format() }}</dd>
                    </div>
                    <div>
                        <dt class="text-sm text-zinc-500 dark:text-zinc-400">{{ __('Kept') }}</dt>
                        <dd class="font-semibold tabular-nums">{{ $this->income['total_received']->minus($this->income['total_refunded'])->format() }}</dd>
                    </div>
                </dl>

                <div
                    class="h-72"
                    wire:key="income-{{ $period }}"
                    wire:ignore
                    x-data="barChart(@js($this->incomeChart))"
                >
                    <canvas x-ref="canvas" role="img" aria-label="{{ __('Money received and refunded, :period', ['period' => $this->periods[$period] ?? '']) }}"></canvas>
                </div>

                <flux:text size="sm">{{ __('Received counts payments on the day they were paid; refunded counts refunds on the day the money went back. Only :currency is shown.', ['currency' => $this->income['currency']]) }}</flux:text>
            @endif
        </flux:card>
    </section>

    <section class="flex flex-col gap-4">
        <div class="flex flex-wrap items-end justify-between gap-4">
            <flux:heading size="lg" level="2">{{ __('Usage') }}</flux:heading>

            <flux:select wire:model.live="type" :aria-label="__('Filter by kind of listing')" class="sm:max-w-56">
                <flux:select.option value="">{{ __('Every listing') }}</flux:select.option>

                @foreach ([ItemType::Tour, ItemType::Hotel] as $case)
                    <flux:select.option :value="$case->value">{{ $case->label() }}</flux:select.option>
                @endforeach
            </flux:select>
        </div>

        @if ($this->usage !== [])
            <flux:card>
                <div
                    class="h-72"
                    wire:key="usage-{{ $type }}"
                    wire:ignore
                    x-data="barChart(@js($this->usageChart))"
                >
                    <canvas x-ref="canvas" role="img" aria-label="{{ __('How full the ten fullest options are') }}"></canvas>
                </div>
            </flux:card>
        @endif

        <flux:table>
            <flux:table.columns>
                <flux:table.column>{{ __('Option') }}</flux:table.column>
                <flux:table.column class="max-sm:hidden">{{ __('Counted over') }}</flux:table.column>
                <flux:table.column align="end">{{ __('Held') }}</flux:table.column>
                <flux:table.column align="end" class="max-sm:hidden">{{ __('Offered') }}</flux:table.column>
                <flux:table.column align="end">{{ __('Used') }}</flux:table.column>
            </flux:table.columns>

            <flux:table.rows>
                @forelse ($this->usage as $row)
                    <flux:table.row :key="$row['option']->id" data-test="usage-{{ $row['option']->id }}">
                        <flux:table.cell>
                            <span class="font-medium">{{ $row['option']->item?->name }}</span>
                            <flux:text size="sm">{{ $row['option']->name }}</flux:text>
                        </flux:table.cell>

                        <flux:table.cell class="max-sm:hidden">
                            {{ $row['option']->availability_mode === AvailabilityMode::Nightly ? __('Next 30 nights') : __('Departure') }}
                        </flux:table.cell>

                        <flux:table.cell align="end" class="tabular-nums">{{ $row['held'] }}</flux:table.cell>
                        <flux:table.cell align="end" class="tabular-nums max-sm:hidden">{{ $row['capacity'] }}</flux:table.cell>
                        <flux:table.cell align="end" class="font-medium tabular-nums">{{ $row['percent'] }}%</flux:table.cell>
                    </flux:table.row>
                @empty
                    <flux:table.row>
                        <flux:table.cell colspan="5" class="py-12 text-center">{{ __('No option has stock to fill yet.') }}</flux:table.cell>
                    </flux:table.row>
                @endforelse
            </flux:table.rows>
        </flux:table>

        <flux:text size="sm">{{ __('Rooms count room-nights held over the next 30 nights; seats count the tour\'s departure. Visas never run out, so they are not listed.') }}</flux:text>
    </section>
</div>
