<?php

namespace App\Console\Commands;

use App\Messaging\ConsumerCommand;
use App\Messaging\Handlers\BroadcastOrderEvent;
use App\Messaging\InvalidMessage;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Support\Facades\Log;
use JsonException;
use PhpAmqpLib\Channel\AMQPChannel;
use PhpAmqpLib\Message\AMQPMessage;
use Throwable;

/**
 * The realtime bridge ("realtime-bridge" container): reads order events from RabbitMQ and pushes
 * them to the WebSocket server (Reverb), which delivers them to the open apps instantly.
 *
 * Live updates are different from e-mails: an update is only useful while it is fresh, and the
 * screens reload their data whenever they (re)connect. So:
 *   - Reverb down → wait 1 s and put the message back (nack + requeue) to try again;
 *   - a message older than REALTIME_MAX_AGE_SECONDS → dropped (nobody needs it any more);
 *   - a broken message → dropped and logged.
 */
#[Signature('realtime:bridge')]
#[Description('Forward order events from RabbitMQ to the WebSocket server (runs until stopped)')]
class RunRealtimeBridge extends ConsumerCommand
{
    public function __construct(private readonly BroadcastOrderEvent $broadcast)
    {
        parent::__construct();
    }

    protected function queue(): string
    {
        return config('rabbitmq.queues.realtime');
    }

    protected function process(AMQPMessage $message, AMQPChannel $channel): void
    {
        $id = $message->has('message_id') ? $message->get('message_id') : 'no-id';

        $age = $message->has('timestamp') ? time() - (int) $message->get('timestamp') : 0;
        if ($age > config('rabbitmq.realtime.max_age_seconds')) {
            $message->ack();
            $this->warn("Dropped {$id}: {$age} s old, too late for a live update");

            return;
        }

        try {
            $event = json_decode($message->getBody(), true, flags: JSON_THROW_ON_ERROR);
            ($this->broadcast)(is_array($event) ? $event : []);

            $message->ack();
            $this->info("Broadcast {$id} ({$message->get('type')})");
        } catch (InvalidMessage|JsonException $e) {
            $message->ack();
            Log::warning('[realtime:bridge] dropped a broken message', ['message_id' => $id, 'error' => $e->getMessage()]);
        } catch (Throwable $e) {
            Log::warning('[realtime:bridge] Reverb not reachable, will retry', ['message_id' => $id, 'error' => $e->getMessage()]);
            $this->warn("Broadcast failed ({$e->getMessage()}), retrying...");
            sleep(1);
            // nack(requeue: true): give it back to RabbitMQ, it is delivered again right away.
            $message->nack(true);
        }
    }
}
