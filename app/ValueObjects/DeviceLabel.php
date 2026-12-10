<?php

namespace App\ValueObjects;

/**
 * A short name for the device behind a browser's user agent, such as
 * "Chrome on Windows", for the signed-in devices list. Uses the same rules
 * the passkey form uses to name a new passkey.
 */
final class DeviceLabel
{
    /** @var array<string, string> pattern => browser, first match wins */
    private const BROWSERS = [
        '/Edg|Edge/' => 'Edge',
        '/OPR|Opera|OPiOS/' => 'Opera',
        '/Firefox|FxiOS/' => 'Firefox',
        '/Chrome|CriOS/' => 'Chrome',
        '/Safari/' => 'Safari',
    ];

    /** @var array<string, string> pattern => system, first match wins */
    private const SYSTEMS = [
        '/iPhone/' => 'iPhone',
        '/iPad|Macintosh(?=.*Mobile)/' => 'iPad',
        '/Android/' => 'Android',
        '/Mac/' => 'Mac',
        '/Windows/' => 'Windows',
        '/Linux/' => 'Linux',
    ];

    public static function fromUserAgent(?string $userAgent): string
    {
        $browser = self::firstMatch(self::BROWSERS, (string) $userAgent);
        $system = self::firstMatch(self::SYSTEMS, (string) $userAgent);

        return match (true) {
            $browser !== null && $system !== null => __(':browser on :system', ['browser' => $browser, 'system' => $system]),
            $browser !== null => $browser,
            $system !== null => $system,
            default => __('Unknown device'),
        };
    }

    /**
     * @param  array<string, string>  $patterns
     */
    private static function firstMatch(array $patterns, string $userAgent): ?string
    {
        foreach ($patterns as $pattern => $name) {
            if (preg_match($pattern, $userAgent) === 1) {
                return $name;
            }
        }

        return null;
    }
}
