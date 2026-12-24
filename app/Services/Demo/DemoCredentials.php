<?php

namespace App\Services\Demo;

use App\Enums\Role;
use App\Models\Tenant;
use App\Models\User;
use Database\Seeders\Demo\DemoAgencies;
use Illuminate\Support\Facades\Hash;
use LogicException;

/**
 * Writes the demo's sign-ins out as Markdown (`demo:check --write`), from the
 * accounts as they are in the database. An account whose password is not the
 * one it was given is refused rather than listed wrongly.
 */
class DemoCredentials
{
    /**
     * Get the whole document.
     */
    public function toMarkdown(): string
    {
        $superAdmin = User::query()->where('role', Role::SuperAdmin)->where('email', config('demo.super_admin.email'))->firstOrFail();

        $lines = [
            '# Demo accounts and credentials',
            '',
            'For demonstration and testing only. Keep this file private: it is gitignored, and must never be',
            'published, committed or served by the app.',
            '',
            '## 1. Super Admin Account',
            '',
            'Signs in at '.config('app.url').'/admin/login. Change this password as soon as the demo is in place.',
            '',
            ...$this->table([$superAdmin], 'All agencies (platform)'),
        ];

        foreach (DemoAgencies::all() as $index => $agency) {
            $lines = [...$lines, '', ...$this->agency($index + 2, Tenant::query()->findOrFail($agency['id']))];
        }

        return implode("\n", $lines)."\n";
    }

    /**
     * @return list<string>
     */
    private function agency(int $number, Tenant $tenant): array
    {
        $subscription = $tenant->liveSubscription()->firstOrFail();
        $locality = (string) $tenant->locality;

        return [
            "## {$number}. {$locality} Tenant",
            '',
            '### Tenant information',
            '',
            "- **Agency:** {$tenant->name}",
            '- **Domain:** '.$tenant->domains()->pluck('domain')->implode(', '),
            "- **Tenant id:** {$tenant->id}",
            '',
            '### Subscription plan',
            '',
            "- **Plan:** {$subscription->plan_name}",
            "- **Status:** {$subscription->status->label()}",
            '- **Start date:** '.$subscription->starts_on->toFormattedDateString(),
            '- **Expiration date:** '.$subscription->current_period_end_on->toFormattedDateString(),
            '',
            '### Employee accounts',
            '',
            'They sign in on the agency\'s own domain, at `/login`.',
            '',
            ...$this->table(array_values($tenant->staff()->orderBy('role')->orderBy('id')->get()->all()), $locality),
            '',
            '### Customer accounts',
            '',
            'They sign in in the agency\'s mobile app.',
            '',
            ...$this->table(array_values($tenant->customers()->orderBy('id')->get()->all()), $locality),
        ];
    }

    /**
     * @param  list<User>  $accounts
     * @return list<string>
     */
    private function table(array $accounts, string $tenant): array
    {
        return [
            '| Full name | Email address | Password | Role | Assigned tenant |',
            '| --- | --- | --- | --- | --- |',
            ...array_map(fn (User $account): string => sprintf(
                '| %s | %s | `%s` | %s | %s |',
                $account->full_name,
                $account->email,
                $this->passwordOf($account),
                $account->role->label(),
                $tenant,
            ), $accounts),
        ];
    }

    private function passwordOf(User $account): string
    {
        $password = DemoAgencies::passwordFor($account->role);

        return Hash::check($password, $account->password)
            ? $password
            : throw new LogicException("The password of user [{$account->id}] is not the one it was seeded with, so it cannot be listed.");
    }
}
