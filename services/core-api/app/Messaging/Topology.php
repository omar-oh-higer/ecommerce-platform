<?php

namespace App\Messaging;

use PhpAmqpLib\Channel\AMQPChannel;
use PhpAmqpLib\Exchange\AMQPExchangeType;
use PhpAmqpLib\Wire\AMQPTable;

/**
 * The layout of exchanges and queues ("topology"):
 *
 *                                       binding "order.placed"
 *   exchange "shop.events" (topic) ─────────────────────────────► email.order-placed ──► email-worker
 *              │                                                     ▲        │
 *              │                                     after the delay │        │ failed, attempts left
 *              │                                                     │        ▼
 *              │                                            email.order-placed.retry
 *              │
 *              │                                    failed every attempt ──► email.order-placed.dlq  (DLQ)
 *              │
 *              │  binding "order.*"
 *              └────────────────────────────────────► realtime.broadcast ──► realtime-bridge ──► Reverb
 *
 * Declaring is idempotent: if a queue already exists with the same settings nothing happens.
 * Everyone who connects (relay, workers) declares it, so the order in which containers start
 * does not matter, and a queue exists BEFORE its worker ever runs: messages wait in it.
 */
final class Topology
{
    public static function declare(AMQPChannel $channel): void
    {
        $exchange = config('rabbitmq.exchange');
        $queues = config('rabbitmq.queues');

        // exchange_declare(name, type, passive, durable, auto_delete)
        // durable = survives a broker restart.
        $channel->exchange_declare($exchange, AMQPExchangeType::TOPIC, false, true, false);

        // queue_declare(name, passive, durable, exclusive, auto_delete, nowait, arguments)
        $channel->queue_declare($queues['email'], false, true, false, false);
        $channel->queue_bind($queues['email'], $exchange, 'order.placed');

        // The retry queue has no consumer. A message put here carries an "expiration" (the delay);
        // when it expires RabbitMQ "dead-letters" it to the default exchange ('') with the routing key
        // of the main e-mail queue — i.e. it goes back to the worker for another try.
        $channel->queue_declare($queues['email_retry'], false, true, false, false, false, new AMQPTable([
            'x-dead-letter-exchange' => '',
            'x-dead-letter-routing-key' => $queues['email'],
        ]));

        // The DLQ (dead letter queue) has no consumer either: messages stay here until a person
        // fixes the cause and runs `php artisan emails:requeue-dead`.
        $channel->queue_declare($queues['email_dead'], false, true, false, false);

        // "*" matches exactly one word: order.placed, order.status_changed, ...
        $channel->queue_declare($queues['realtime'], false, true, false, false);
        $channel->queue_bind($queues['realtime'], $exchange, 'order.*');
    }
}
