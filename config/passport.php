<?php

declare(strict_types=1);

/*
| Passport signs the tokens the assistant's connector uses. The keys come from
| the environment (php artisan assistant:keys prints them): files in storage
| would be lost each time the container is recreated.
*/

return [

    'guard' => 'web',

    'middleware' => ['throttle:30,1'],

    'private_key' => env('PASSPORT_PRIVATE_KEY'),

    'public_key' => env('PASSPORT_PUBLIC_KEY'),

    'connection' => null,

];
