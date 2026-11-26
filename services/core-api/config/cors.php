<?php

/*
|--------------------------------------------------------------------------
| Cross-Origin Resource Sharing (CORS)
|--------------------------------------------------------------------------
|
| The web dashboard runs on another origin (e.g. http://localhost:5050) than the API
| (http://localhost:8000), so the browser asks the API for permission first ("CORS").
| Laravel's defaults, plus one change for requirement 5:
|
|   exposed_headers: a browser only lets JavaScript read a few standard response headers.
|   X-Served-By (which replica answered) must be listed here, or the dashboard cannot show it.
|   (The mobile app is not a browser: it can always read every header.)
*/

return [

    'paths' => ['api/*'],

    'allowed_methods' => ['*'],

    'allowed_origins' => ['*'],

    'allowed_origins_patterns' => [],

    'allowed_headers' => ['*'],

    'exposed_headers' => ['X-Served-By'],

    // Before a request with a token, the browser first asks "may I?" (an OPTIONS "preflight").
    // With 0 it asked before EVERY request: each dashboard call cost the server 2 requests, and
    // the preflights took turns on the replicas too. Now the browser remembers the answer 1 hour.
    'max_age' => 3600,

    // The API uses Bearer tokens, never cookies.
    'supports_credentials' => false,

];
