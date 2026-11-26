<?php

namespace App\Console\Commands;

use App\Messaging\OutboxRelay;
use App\Messaging\RabbitMQ;
use App\Models\OutboxMessage;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;
use PhpAmqpLib\Connection\AbstractConnection;
use Throwable;

/**
 * Runs forever in the "outbox-relay" container: publishes the events from the outbox table to
 * RabbitMQ, in order, a few hundred milliseconds after they were written.
 *
 * RabbitMQ down? The publish throws, the rows stay unpublished, and we try again every 3 s.
 * Nothing is lost and the users notice nothing (their requests never talk to RabbitMQ).
 */
#[Signature('outbox:relay')]
#[Description('Publish the events waiting in the outbox table to RabbitMQ (runs until stopped)')]
class RelayOutbox extends Command
{
    private bool $stopping = false;

    public function handle(OutboxRelay $relay): int
    {
        // Stop cleanly on `docker stop` (SIGQUIT, see ConsumerCommand), SIGTERM or Ctrl+C.
        $this->trap([SIGQUIT, SIGTERM, SIGINT], fn () => $this->stopping = true);

        $pollMicroseconds = config('rabbitmq.outbox.poll_ms') * 1000;
        $nextPrune = 0;

        while (! $this->stopping) {
            $connection = null;

            try {
                $connection = RabbitMQ::connect();
                $channel = RabbitMQ::channel($connection);
                $this->info('Relaying outbox events to RabbitMQ...');

                while (! $this->stopping) {
                    $sent = $relay->relayPending(function (OutboxMessage $message) use ($channel) {
                        RabbitMQ::publish(
                            $channel,
                            RabbitMQ::message(json_encode($message->payload), [
                                'message_id' => $message->event_id,
                                'type' => $message->type,
                                'timestamp' => $message->created_at->getTimestamp(),
                            ]),
                            config('rabbitmq.exchange'),
                            $message->type, // routing key: the queues bound to it receive a copy
                        );
                        $this->line("Published {$message->type} {$message->event_id}");
                    });

                    if (time() >= $nextPrune) {
                        $relay->prune(config('rabbitmq.outbox.keep_days'));
                        $nextPrune = time() + 600;
                    }

                    // This loop does not read from RabbitMQ, so answer the heartbeats by hand;
                    // otherwise the broker would think we died and close the connection.
                    $connection->checkHeartBeat();

                    if ($sent === 0) {
                        usleep($pollMicroseconds);
                    }
                }
            } catch (Throwable $e) {
                if ($this->stopping) {
                    break;
                }
                Log::warning('[outbox:relay] publishing failed, retrying in 3 s', ['error' => $e->getMessage()]);
                $this->warn('Publishing failed ('.$e->getMessage().'), retrying in 3 s...');
                sleep(3);
            } finally {
                $this->closeQuietly($connection);
            }
        }

        return self::SUCCESS;
    }

    private function closeQuietly(?AbstractConnection $connection): void
    {
        try {
            $connection?->close();
        } catch (Throwable) {
        }
    }
}
