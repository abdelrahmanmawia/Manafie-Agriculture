<?php

// Phone notifications (Web Push, PushSender). Generate the keys once per server with
// `php artisan webpush:keys`; replacing them cuts every device that turned notifications on.
return [
    'subject' => env('WEBPUSH_SUBJECT', env('APP_URL', 'https://localhost')),
    'public_key' => env('WEBPUSH_PUBLIC_KEY'),
    'private_key' => env('WEBPUSH_PRIVATE_KEY'),
];
