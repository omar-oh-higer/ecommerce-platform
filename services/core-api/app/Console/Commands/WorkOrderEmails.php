<?php

namespace App\Console\Commands;

use App\Messaging\ConsumerCommand;
use App\Messaging\EmailBeingSent;
use App\Messaging\Handlers\SendOrderConfirmationEmail;
use App\Messaging\InvalidMessage;
use App\Messaging\RabbitMQ;
use App\Messaging\RetryPolicy;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use JsonException;
use PhpAmqpLib\Channel\AMQPChannel;
use PhpAmqpLib\Message\AMQPMessage;
use PhpAmqpLib\Wire\AMQPTable;
use Throwable;

/**
 * The e-mail worker ("email-worker" container): an independent process that reads
 * "order.placed" messages and sends the confirmation e-mail through an SMTP mail service.
 *
 * For each message:
 *   success                        → ack (RabbitMQ deletes it)
 *   failed, attempts left          → copy to the retry queue (waits EMAIL_RETRY_DELAY_MS), then ack
 *   failed every attempt / broken  → copy to the DLQ with the error, then ack
 *
 * The copy is always published (and confirmed) BEFORE the ack. If the worker dies between the
 * two, the original is redelivered: a possible duplicate, never a loss.
 */
#[Signature('emails:work')]
#[Description('Send order confirmation e-mails from RabbitMQ (runs until stopped)')]
class WorkOrderEmails extends ConsumerCommand
{
    public function __construct(private readonly SendOrderConfirmationEmail $sendEmail)
    {
        parent::__construct();
    }

    protected function queue(): string
    {
        return config('rabbitmq.queues.email');
    }

    protected function process(AMQPMessage $message, AMQPChannel $channel): void
    {
        $attempt = self::previousAttempts($message) + 1;
        $id = $message->has('message_id') ? $message->get('message_id') : 'no-id';

        try {
            $event = json_decode($message->getBody(), true, flags: JSON_THROW_ON_ERROR);
            $sent = ($this->sendEmail)(is_array($event) ? $event : []);
            $order = $this->orderOf($message);

            $message->ack();
            // With 3 workers, `docker compose logs email-worker` prefixes each line with the worker
            // (email-worker-1/2/3): these lines show who handled which order, and that each order
            // was e-mailed exactly once.
            $sent
                ? $this->info("Sent e-mail for order {$order} (event {$id}, attempt {$attempt})")
                : $this->line("Skipped duplicate for order {$order} (event {$id}): already sent by another worker");
        } catch (EmailBeingSent $e) {
            // Another worker is sending this very e-mail right now: look again after the retry delay.
            // Not a failure: the attempt counter is NOT increased, so this can never end in the DLQ.
            RabbitMQ::publish($channel, $this->copyOf($message, $attempt - 1, $e, RetryPolicy::Retry), '', config('rabbitmq.queues.email_retry'));
            $message->ack();
            $this->line("Order {$this->orderOf($message)} is being e-mailed by another worker right now: checking again shortly");
        } catch (Throwable $e) {
            // A body that is not even JSON can never succeed: treat it as a broken message.
            $error = $e instanceof JsonException ? new InvalidMessage('Body is not valid JSON.') : $e;
            $decision = RetryPolicy::decide($attempt, config('rabbitmq.email.max_attempts'), $error);

            $target = $decision === RetryPolicy::Retry
                ? config('rabbitmq.queues.email_retry')
                : config('rabbitmq.queues.email_dead');

            RabbitMQ::publish($channel, $this->copyOf($message, $attempt, $error, $decision), '', $target);
            $message->ack();

            Log::warning("[emails:work] attempt {$attempt} failed → {$decision->value}", ['message_id' => $id, 'error' => $error->getMessage()]);
            $this->warn("Attempt {$attempt} for {$id} failed: {$error->getMessage()} → {$target}");
        }
    }

    /** "#42": the order number, for the log lines. */
    private function orderOf(AMQPMessage $message): string
    {
        $event = json_decode($message->getBody(), true);

        return '#'.(is_array($event) ? ($event['order']['id'] ?? '?') : '?');
    }

    /** Same body and id, plus the attempt number and the last error (visible in the RabbitMQ UI). */
    private function copyOf(AMQPMessage $message, int $attempt, Throwable $error, RetryPolicy $decision): AMQPMessage
    {
        $properties = [
            'application_headers' => new AMQPTable([
                'x-attempt' => $attempt,
                'x-last-error' => Str::limit($error->getMessage(), 500),
            ]),
        ];

        if ($message->has('message_id')) {
            $properties['message_id'] = $message->get('message_id');
        }

        // Only in the retry queue: after this many ms RabbitMQ sends it back to the main queue.
        if ($decision === RetryPolicy::Retry) {
            $properties['expiration'] = (string) config('rabbitmq.email.retry_delay_ms');
        }

        return RabbitMQ::message($message->getBody(), $properties);
    }
}
