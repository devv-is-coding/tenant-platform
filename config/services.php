<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Third Party Services
    |--------------------------------------------------------------------------
    |
    | This file is for storing the credentials for third party services such
    | as Resend, Postmark, AWS, and more. This file provides the de facto
    | location for this type of information, allowing packages to have
    | a conventional file to locate the various service credentials.
    |
    */

    'ses' => [
        'key' => env('AWS_ACCESS_KEY_ID'),
        'secret' => env('AWS_SECRET_ACCESS_KEY'),
        'region' => env('AWS_DEFAULT_REGION', 'us-east-1'),
    ],

    /*
    | OpenStreetMap's geocoder, for placing a tour's stops on the staff map
    | (TS-3). No key: its usage policy asks for a real User-Agent and at most
    | one request a second, which NominatimGeocoder keeps to, caching every
    | answer.
    */
    'nominatim' => [
        'url' => 'https://nominatim.openstreetmap.org/search',
        'user_agent' => 'TenantPlatform/1.0 (staff itinerary map)',
    ],

];
