<?php

/*
|--------------------------------------------------------------------------
| Broadcasting (requirement 4: live updates)
|--------------------------------------------------------------------------
|
| "Broadcasting" = Laravel sending an event to a WebSocket server, which forwards it to the
| connected apps. Our WebSocket server is Laravel Reverb (container "reverb"). It speaks the
| Pusher protocol, so Laravel talks to it with the Pusher client library.
|
| Docker: BROADCAST_CONNECTION=reverb. Tests: "null" (nothing is sent anywhere).
*/

return [

    'default' => env('BROADCAST_CONNECTION', 'null'),

    'connections' => [

        'reverb' => [
            'driver' => 'reverb',
            // Public id + key, and the secret used to sign channel subscriptions (never sent to apps).
            'key' => env('REVERB_APP_KEY'),
            'secret' => env('REVERB_APP_SECRET'),
            'app_id' => env('REVERB_APP_ID'),
            'options' => [
                // Where the BACKEND reaches Reverb (inside Docker: http://reverb:8080).
                'host' => env('REVERB_HOST', 'reverb'),
                'port' => env('REVERB_PORT', 8080),
                'scheme' => env('REVERB_SCHEME', 'http'),
                'useTLS' => env('REVERB_SCHEME', 'http') === 'https',
            ],
            'client_options' => [
                // A down Reverb must not hang the bridge.
                'timeout' => 3,
            ],
        ],

        'log' => [
            'driver' => 'log',
        ],

        'null' => [
            'driver' => 'null',
        ],

    ],

];
