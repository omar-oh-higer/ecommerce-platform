<?php

namespace App\Messaging;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;
use PhpAmqpLib\Channel\AMQPChannel;
use PhpAmqpLib\Connection\AbstractConnection;
use PhpAmqpLib\Exception\AMQPTimeoutException;
use PhpAmqpLib\Message\AMQPMessage;
use Throwable;

/**
 * Base for the long-running processes that read a RabbitMQ queue (email-worker, realtime-bridge).
 *
 * The loop:
 *   1. connect and declare the topology;
 *   2. ask for ONE message at a time (prefetch 1);
 *   3. hand each message to process(), which must ack (done) or nack it;
 *   4. if the connection breaks (RabbitMQ restarted...), wait 3 s and start again.
 *
 * Why a message is never lost when the worker dies: the broker deletes a message only when it
 * receives the ack. A message being processed by a worker that crashes (or is killed) was never
 * acked, so as soon as the connection drops RabbitMQ puts it back in the queue for the next worker.
 */
abstract class ConsumerCommand extends Command
{
    private bool $stopping = false;

    /** The queue name to read from. */
    abstract protected function queue(): string;

    /** Handle one message. Must end with $message->ack() or $message->nack(...). */
    abstract protected function process(AMQPMessage $message, AMQPChannel $channel): void;

    public function handle(): int
    {
        // Finish the current message, then exit, instead of being cut in the middle.
        //   SIGQUIT: what `docker stop` really sends to our containers (inherited from the php-fpm
        //            base image). Requirement 5 finding: before it was handled here, the signal was
        //            IGNORED (a container's main process ignores signals it has no handler for), so
        //            Docker waited 10 s and then KILLED the worker (exit 137) — possibly between
        //            sending an e-mail and acknowledging it.
        //   SIGTERM: other tools (Kubernetes...).   SIGINT: Ctrl+C in a terminal.
        $this->trap([SIGQUIT, SIGTERM, SIGINT], function () {
            $this->info('Stopping after the current message...');
            $this->stopping = true;
        });

        while (! $this->stopping) {
            $connection = null;

            try {
                $connection = RabbitMQ::connect();
                $channel = RabbitMQ::channel($connection);

                // Prefetch 1: the broker sends the next message only after this one is acked.
                // basic_qos(prefetch_size, prefetch_count, global)
                $channel->basic_qos(0, 1, false);

                // basic_consume(queue, consumer_tag, no_local, no_ack, exclusive, nowait, callback)
                // no_ack = false: WE acknowledge, after the work is really done ("manual ack").
                $channel->basic_consume($this->queue(), '', false, false, false, false,
                    fn (AMQPMessage $message) => $this->process($message, $channel));

                $this->info("Waiting for messages on [{$this->queue()}]...");

                while (! $this->stopping && $channel->is_consuming()) {
                    try {
                        // Wait up to 1 s for a message (also answers heartbeats), then check the stop flag.
                        $channel->wait(null, false, 1.0);
                    } catch (AMQPTimeoutException) {
                        // Nothing arrived in that second: loop again.
                    }
                }
            } catch (Throwable $e) {
                if ($this->stopping) {
                    break;
                }
                Log::warning("[{$this->getName()}] RabbitMQ connection problem, reconnecting in 3 s", ['error' => $e->getMessage()]);
                $this->warn('RabbitMQ not reachable ('.$e->getMessage().'), retrying in 3 s...');
                sleep(3);
            } finally {
                $this->closeQuietly($connection);
            }
        }

        return self::SUCCESS;
    }

    /** Number of times this message has already been tried (the "x-attempt" header we add on retry). */
    protected static function previousAttempts(AMQPMessage $message): int
    {
        if (! $message->has('application_headers')) {
            return 0;
        }

        return (int) ($message->get('application_headers')->getNativeData()['x-attempt'] ?? 0);
    }

    private function closeQuietly(?AbstractConnection $connection): void
    {
        try {
            $connection?->close();
        } catch (Throwable) {
            // Already broken: nothing to close.
        }
    }
}
