<?php

namespace App\Services\Geocoding;

use App\Exceptions\GeocodingUnavailableException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\RateLimiter;

/**
 * Finds where a place is through OpenStreetMap's Nominatim (TS-3), server
 * side and cached, never from the browser per keystroke: its usage policy
 * asks for a real User-Agent and at most one request a second, or the
 * project is blocked. No API key, so there is none to keep out of the repo.
 *
 * Every answer is cached, "not found" included, so asking again costs
 * nothing. Inside an agency the cache is the agency's own (TA-30's tags);
 * the one-a-second limit is the platform's, shared by every agency.
 */
class NominatimGeocoder
{
    /**
     * How long an answer is kept, in days.
     */
    public const CACHE_DAYS = 30;

    /**
     * Find a place by name, such as "Sapporo, JP".
     *
     * @return array{latitude: float, longitude: float, label: string}|null null when nothing matches
     *
     * @throws GeocodingUnavailableException when the geocoder is busy or does not respond
     */
    public function find(string $place): ?array
    {
        $query = trim((string) preg_replace('/\s+/', ' ', $place));

        if ($query === '') {
            return null;
        }

        $key = 'geocode:'.sha1(mb_strtolower($query));
        $cached = Cache::get($key);

        if (is_array($cached) && array_key_exists('result', $cached)) {
            return $cached['result'];
        }

        $result = null;

        $allowed = RateLimiter::attempt('nominatim', 1, function () use ($query, &$result): void {
            $result = $this->ask($query);
        }, 1);

        if ($allowed === false) {
            throw new GeocodingUnavailableException('The geocoder is busy.');
        }

        Cache::put($key, ['result' => $result], now()->addDays(self::CACHE_DAYS));

        return $result;
    }

    /**
     * Ask Nominatim for its best match.
     *
     * @return array{latitude: float, longitude: float, label: string}|null
     *
     * @throws GeocodingUnavailableException
     */
    private function ask(string $query): ?array
    {
        try {
            $response = Http::withUserAgent((string) config('services.nominatim.user_agent'))
                ->acceptJson()
                ->timeout(5)
                ->get((string) config('services.nominatim.url'), ['q' => $query, 'format' => 'jsonv2', 'limit' => 1]);
        } catch (ConnectionException $unreachable) {
            throw new GeocodingUnavailableException('The geocoder did not respond.', previous: $unreachable);
        }

        if ($response->failed()) {
            throw new GeocodingUnavailableException("The geocoder answered {$response->status()}.");
        }

        $match = $response->json('0');

        if (! is_array($match) || ! isset($match['lat'], $match['lon'])) {
            return null;
        }

        return [
            'latitude' => round((float) $match['lat'], 6),
            'longitude' => round((float) $match['lon'], 6),
            'label' => (string) ($match['display_name'] ?? $query),
        ];
    }
}
