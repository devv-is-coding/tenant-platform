<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Demo agencies (Database\Seeders\Demo, `demo:reset`)
    |--------------------------------------------------------------------------
    |
    | The sign-ins the demo seeders give out. None is in the code, which is
    | public: each comes from the environment, and the seeders refuse to start
    | while one is missing. Every account of a role shares its password. They
    | are only read while seeding, so they can be removed from the environment
    | once the demo data is in place.
    |
    */

    'super_admin' => [
        'email' => env('DEMO_SUPER_ADMIN_EMAIL'),
        'password' => env('DEMO_SUPER_ADMIN_PASSWORD'),
    ],

    'passwords' => [
        'admin' => env('DEMO_ADMIN_PASSWORD'),
        'manager' => env('DEMO_MANAGER_PASSWORD'),
        'staff' => env('DEMO_STAFF_PASSWORD'),
        'customer' => env('DEMO_CUSTOMER_PASSWORD'),
    ],

];
