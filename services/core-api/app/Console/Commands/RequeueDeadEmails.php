<?php

namespace App\Console\Commands;

use App\Messaging\RabbitMQ;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

/**
 * After fixing the cause (e.g. wrong mail password), send the messages waiting in the DLQ
 * back to the e-mail worker. Their attempt counter starts again from zero.
 *
 *   docker compose exec core-api php artisan emails:requeue-dead
 */
#[Signature('emails:requeue-dead {--limit=1000 : Maximum number of messages to move}')]
#[Description('Move the e-mails from the dead letter queue (DLQ) back to the e-mail queue')]
class RequeueDeadEmails extends Command
{
    public function handle(): int
    {
        $connection = RabbitMQ::connect();
        $channel = RabbitMQ::channel($connection);
        $moved = 0;

        // basic_get takes one message at a time (no consumer needed); null = the DLQ is empty.
        while ($moved < (int) $this->option('limit')
            && ($message = $channel->basic_get(config('rabbitmq.queues.email_dead'))) !== null) {
            $properties = $message->has('message_id') ? ['message_id' => $message->get('message_id')] : [];

            // Publish a fresh copy (no attempt header) and only then remove it from the DLQ.
            RabbitMQ::publish($channel, RabbitMQ::message($message->getBody(), $properties), '', config('rabbitmq.queues.email'));
            $message->ack();
            $moved++;
        }

        $channel->close();
        $connection->close();

        $this->info("Moved {$moved} message(s) from the DLQ back to the e-mail queue.");

        return self::SUCCESS;
    }
}
