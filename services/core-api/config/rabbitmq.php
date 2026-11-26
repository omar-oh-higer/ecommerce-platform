<?php

/*
|--------------------------------------------------------------------------
| RabbitMQ (requirement 4: asynchronous processing)
|--------------------------------------------------------------------------
|
| The order events travel through RabbitMQ:
|
|   core-api ──(outbox table)──► outbox-relay ──► exchange "shop.events" ──┬─► queue "email.order-placed" ──► email-worker
|                                                                          └─► queue "realtime.broadcast"  ──► realtime-bridge ──► Reverb
|
| Every name lives here so the publisher and the consumers can never disagree.
| The whole layout is declared in App\Messaging\Topology.
*/

return [

    // Where the broker is. Docker sets these (see docker-compose.yml).
    'host' => env('RABBITMQ_HOST', 'rabbitmq'),
    'port' => (int) env('RABBITMQ_PORT', 5672),
    'user' => env('RABBITMQ_USER', 'guest'),
    'password' => env('RABBITMQ_PASSWORD', 'guest'),
    'vhost' => env('RABBITMQ_VHOST', '/'),

    // Seconds. The broker and the client ping each other this often, so a dead
    // connection (e.g. a crashed worker) is detected and its messages are handed back.
    // The broker gives up after ~2 missed heartbeats. While a worker is sending an e-mail it cannot
    // answer, so this must stay well above the SMTP timeout (config/mail.php: 20 s):
    // 60 s → the broker waits ~120 s, a send gives up after 20 s.
    'heartbeat' => (int) env('RABBITMQ_HEARTBEAT', 60),

    // One "topic" exchange receives every business event. The routing key is the event
    // type ("order.placed", "order.status_changed"); each queue picks the types it wants.
    'exchange' => 'shop.events',

    'queues' => [
        // Order confirmation e-mails.
        'email' => 'email.order-placed',
        // A failed e-mail waits here, then goes back to "email" (see email.retry_delay_ms).
        'email_retry' => 'email.order-placed.retry',
        // DLQ: messages that failed every attempt (or can never succeed) stop here for a human to look at.
        'email_dead' => 'email.order-placed.dlq',
        // Events pushed to browsers / phones over WebSocket.
        'realtime' => 'realtime.broadcast',
    ],

    'email' => [
        // Total attempts (the first try + the retries) before a message goes to the DLQ.
        'max_attempts' => (int) env('EMAIL_MAX_ATTEMPTS', 5),
        // How long a failed message waits in the retry queue before it is tried again.
        'retry_delay_ms' => (int) env('EMAIL_RETRY_DELAY_MS', 10000),
    ],

    'outbox' => [
        // How often the relay looks for new events in the outbox table.
        'poll_ms' => (int) env('OUTBOX_POLL_MS', 300),
        // Published rows are deleted after this many days (they are only kept for debugging).
        'keep_days' => (int) env('OUTBOX_KEEP_DAYS', 3),
    ],

    'realtime' => [
        // A live update older than this is dropped instead of sent: the screens reload
        // their data when they (re)connect, so an old "status changed" is useless by then.
        'max_age_seconds' => (int) env('REALTIME_MAX_AGE_SECONDS', 60),
    ],
];
