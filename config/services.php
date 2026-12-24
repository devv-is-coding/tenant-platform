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

    /*
    | Firebase: customer sign-in (synced with our users table), agent chat in
    | Firestore and the custom tokens staff sign in to it with. The server
    | side uses the service account in FIREBASE_CREDENTIALS (config/firebase.php);
    | `web` is the public web app config the staff chat inbox signs in with.
    */
    'firebase' => [
        'project_id' => env('FIREBASE_PROJECT_ID'),
        'web' => [
            'api_key' => env('FIREBASE_WEB_API_KEY'),
            'auth_domain' => env('FIREBASE_WEB_AUTH_DOMAIN'),
            'app_id' => env('FIREBASE_WEB_APP_ID'),
        ],
    ],

    // The Gemini model the app's assistant asks, sent with GET assistant/context,
    // so replacing one Google retires needs no new release of the app.
    'assistant' => [
        'model' => env('ASSISTANT_MODEL') ?: 'gemini-3.5-flash-lite',
    ],

    // The secret a free cron service sends to wake the app and run the
    // scheduled jobs that are due (ScheduledJobsPingController). Unset, the
    // ping is off.
    'scheduled_jobs' => [
        'ping_token' => env('SCHEDULED_JOBS_PING_TOKEN'),
    ],

    // The key the agencies' app sends with every customer API request
    // (EnsureRequestComesFromTheApp). Unset, the API answers any caller.
    'customer_api' => [
        'key' => env('CUSTOMER_API_KEY'),
    ],

];
