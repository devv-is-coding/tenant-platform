<?php

namespace Database\Seeders\Demo;

use App\Enums\Role;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * What the demo is made of: the three agencies' own files in `data/`, and the
 * sign-ins from config/demo.php. Everything is written out by hand, since
 * production has no Faker, so every run makes the same people and listings.
 *
 * @phpstan-type DemoMember array{role: string, first_name: string, last_name: string, contact_number: string}
 * @phpstan-type DemoTour array{name: string, photo: string, photo_description: string, description: string, meeting_point: string, inclusions: list<string>, exclusions: list<string>, departs_in: int, weekday?: string, days: int, max_adults: int, max_kids: int, baggage: int|null, stops: list<array{string, int, float, float}>, options: list<array{string, string, int}>}
 * @phpstan-type DemoHotel array{name: string, photo: string, photo_description: string, description: string, amenities: list<string>, max_adults: int, options: list<array{string, string, int}>}
 * @phpstan-type DemoVisa array{country: string, description: string, processing: array{int, int}, validity: int, requirements: list<string>}
 * @phpstan-type DemoAgency array{id: string, name: string, locality: string, plan: string, branding: array<string, string|int>, policies: array{tour: string, hotel: string, visa: string}, team: list<DemoMember>, customers: list<array{string, string}>, tours: list<DemoTour>, visas: array<string, string>, hotels: list<DemoHotel>, reviews: list<array{rating: int, title: string, content: string}>}
 */
class DemoAgencies
{
    /**
     * The settings the seeders need, and the environment variable of each.
     */
    private const SETTINGS = [
        'demo.super_admin.email' => 'DEMO_SUPER_ADMIN_EMAIL',
        'demo.super_admin.password' => 'DEMO_SUPER_ADMIN_PASSWORD',
        'demo.passwords.admin' => 'DEMO_ADMIN_PASSWORD',
        'demo.passwords.manager' => 'DEMO_MANAGER_PASSWORD',
        'demo.passwords.staff' => 'DEMO_STAFF_PASSWORD',
        'demo.passwords.customer' => 'DEMO_CUSTOMER_PASSWORD',
    ];

    /**
     * Get every demo agency, in the order they are seeded.
     *
     * @return list<DemoAgency>
     */
    public static function all(): array
    {
        return array_map(function (string $file): array {
            /** @var DemoAgency $agency */
            $agency = require __DIR__."/data/{$file}.php";

            return $agency;
        }, ['dumaguete', 'zamboanguita', 'bayawan']);
    }

    /**
     * Get what the agencies' visa services share, by country.
     *
     * @return array<string, DemoVisa>
     */
    public static function visas(): array
    {
        /** @var array<string, DemoVisa> $visas */
        $visas = require __DIR__.'/data/visas.php';

        return $visas;
    }

    /**
     * Get the pictures a tour or hotel shows after its featured one, each
     * with what it shows.
     *
     * @return array<string, string>
     */
    public static function galleryOf(string $listing): array
    {
        return self::galleries()[$listing] ?? [];
    }

    /**
     * Get the password every demo account of the role shares.
     */
    public static function passwordFor(Role $role): string
    {
        return config()->string($role === Role::SuperAdmin
            ? 'demo.super_admin.password'
            : 'demo.passwords.'.mb_strtolower($role->name));
    }

    /**
     * Get a person's email and username. Every address is under example.com,
     * which is reserved for examples, so no message can reach a real person;
     * a team member's also names the agency.
     *
     * @param  DemoAgency|null  $agency  the agency, for a team member
     * @return array{email: string, username: string}
     */
    public static function identityOf(string $firstName, string $lastName, ?array $agency = null): array
    {
        $names = [Str::slug($firstName, ''), Str::slug($lastName, '')];
        $domain = $agency === null ? 'example.com' : Str::after((string) $agency['branding']['support_email'], '@');

        return ['email' => implode('.', $names).'@'.$domain, 'username' => implode('_', $names)];
    }

    /**
     * Get the environment variables that are not set yet.
     *
     * @return list<string>
     */
    public static function missingSettings(): array
    {
        return array_values(array_filter(
            self::SETTINGS,
            fn (string $variable, string $key): bool => blank(config($key)),
            ARRAY_FILTER_USE_BOTH,
        ));
    }

    /**
     * Get the bundled photos the listings name that are not there.
     *
     * @return list<string>
     */
    public static function missingPhotos(): array
    {
        $photos = array_merge(...array_map(
            fn (array $agency): array => [...array_column($agency['tours'], 'photo'), ...array_column($agency['hotels'], 'photo')],
            self::all(),
        ), ...array_map(array_keys(...), array_values(self::galleries())));

        return array_values(array_filter($photos, fn (string $photo): bool => ! is_file(self::photoPath($photo))));
    }

    /**
     * Get where a bundled photo is. Each is freely licensed from Wikimedia
     * Commons; photos/credits.json names its author and licence.
     */
    public static function photoPath(string $photo): string
    {
        return database_path('seeders/photos/'.$photo);
    }

    /**
     * @return array<string, array<string, string>>
     */
    private static function galleries(): array
    {
        /** @var array<string, array<string, string>> $galleries */
        $galleries = require __DIR__.'/data/galleries.php';

        return $galleries;
    }

    /**
     * Refuse to start on anything a run would stumble over halfway.
     */
    public static function ensureReady(): void
    {
        $missing = [...self::missingSettings(), ...self::missingPhotos()];

        if ($missing !== []) {
            throw new RuntimeException('The demo data cannot be seeded; missing: '.implode(', ', $missing).'.');
        }
    }
}
