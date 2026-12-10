<?php

return [
    /*
    |--------------------------------------------------------------------------
    | OPERATIONAL DEMO (isolated)
    |--------------------------------------------------------------------------
    |
    | Used only by `php artisan demo:prepare` under APP_ENV=demo with the
    | database/demo.sqlite file (see App\Support\DemoEnvironment). The password
    | for synthetic demo accounts is read from the git-ignored .env.demo and is
    | never printed, logged or committed.
    |
    */
    'password' => env('DEMO_PASSWORD'),
];
