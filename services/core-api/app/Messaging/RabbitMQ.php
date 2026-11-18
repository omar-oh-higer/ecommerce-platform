<?php

namespace App\Messaging;

use PhpAmqpLib\Channel\AMQPChannel;
use PhpAmqpLib\Connection\AbstractConnection;
use PhpAmqpLib\Connection\AMQPConnectionConfig;
use PhpAmqpLib\Connection\AMQPConnectionFactory;
use PhpAmqpLib\Message\AMQPMessage;
use RuntimeException;

/**
 * The only place that knows how to talk to RabbitMQ.
 *
 * Words used below:
 *  - connection: one TCP connection to the broker.
 *  - channel:    a lightweight "session" inside the connection; every command goes through one.
 *  - exchange:   the post office. Publishers send to an exchange, never to a queue directly.
 *  - queue:      a mailbox. The exchange copies each message into every queue whose binding matches.
 *  - ack:        the consumer telling the broker "done, you may delete it". Until then the broker keeps it.
 */
final class RabbitMQ
{
    public static function connect(): AbstractConnection
    {
        $config = new AMQPConnectionConfig;
        $config->setHost(config('rabbitmq.host'));
        $config->setPort(config('rabbitmq.port'));
        $config->setUser(config('rabbitmq.user'));
        $config->setPassword(config('rabbitmq.password'));
        $config->setVhost(config('rabbitmq.vhost'));
        // Give up quickly when the broker is down; the callers retry.
        $config->setConnectionTimeout(3.0);
        // The library requires read/write timeouts of at least twice the heartbeat.
        $heartbeat = config('rabbitmq.heartbeat');
        $config->setHeartbeat($heartbeat);
        $config->setReadTimeout($heartbeat * 2);
        $config->setWriteTimeout($heartbeat * 2);

        return AMQPConnectionFactory::create($config);
    }

    /**
     * Opens a channel ready to publish safely, and makes sure every exchange and queue exists.
     *
     * "Publisher confirms": after each publish the broker answers ack (stored on disk) or nack
     * (refused). We wait for that answer, so "published" really means "the broker has it".
     */
    public static function channel(AbstractConnection $connection): AMQPChannel
    {
        $channel = $connection->channel();
        $channel->confirm_select();
        $channel->set_nack_handler(fn () => throw new RuntimeException('RabbitMQ refused to store the message.'));

        Topology::declare($channel);

        return $channel;
    }

    /**
     * Publish and wait (max 5 s) until the broker confirms it stored the message.
     * Throws when the broker refuses it or does not answer, so the caller never assumes success.
     *
     * $exchange '' is RabbitMQ's "default exchange": it delivers straight to the queue named $routingKey.
     */
    public static function publish(AMQPChannel $channel, AMQPMessage $message, string $exchange, string $routingKey): void
    {
        $channel->basic_publish($message, $exchange, $routingKey);
        $channel->wait_for_pending_acks(5.0);
    }

    /**
     * A JSON message that survives a broker restart ("persistent" = written to disk).
     *
     * @param  array<string, mixed>  $properties  extra AMQP properties (message_id, headers, expiration...)
     */
    public static function message(string $body, array $properties = []): AMQPMessage
    {
        return new AMQPMessage($body, $properties + [
            'content_type' => 'application/json',
            'delivery_mode' => AMQPMessage::DELIVERY_MODE_PERSISTENT,
        ]);
    }
}
