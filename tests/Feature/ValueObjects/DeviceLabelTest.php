<?php

use App\ValueObjects\DeviceLabel;

test('a user agent is named by its browser and system', function (?string $userAgent, string $label) {
    expect(DeviceLabel::fromUserAgent($userAgent))->toBe($label);
})->with([
    'chrome on windows' => ['Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/131.0 Safari/537.36', 'Chrome on Windows'],
    'edge, not chrome' => ['Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/131.0 Safari/537.36 Edg/131.0', 'Edge on Windows'],
    'safari on iphone' => ['Mozilla/5.0 (iPhone; CPU iPhone OS 18_1 like Mac OS X) AppleWebKit/605.1.15 (KHTML, like Gecko) Version/18.1 Mobile/15E148 Safari/604.1', 'Safari on iPhone'],
    'chrome on android, not linux' => ['Mozilla/5.0 (Linux; Android 15; Pixel 8) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/131.0 Mobile Safari/537.36', 'Chrome on Android'],
    'a system only' => ['curl/8.5.0 (Windows)', 'Windows'],
    'nothing known' => ['curl/8.5.0', 'Unknown device'],
    'no user agent' => [null, 'Unknown device'],
]);
