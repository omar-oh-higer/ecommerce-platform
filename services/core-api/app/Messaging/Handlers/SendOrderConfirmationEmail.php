<?php

namespace App\Messaging\Handlers;

use App\Mail\OrderConfirmation;
use App\Messaging\InvalidMessage;
use App\Messaging\OrderEvents;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Validator;

/**
 * The e-mail worker's job for one "order.placed" message: send the confirmation e-mail.
 *
 * Throws InvalidMessage when the message can never be sent (→ DLQ at once),
 * or any other exception when sending failed (→ retried later).
 *
 * Exactly one e-mail per order, even with 3 workers (requirement 5):
 * RabbitMQ delivers "at least once", so in rare cases (a crash right after sending, before the
 * ack; the relay publishing an event again) the same event arrives twice. With several workers
 * the two copies can be handled at the SAME moment by two workers. A plain
 * "already sent? → send → remember" lets both pass the check before either remembers
 * (a race condition: measured, 3 copies → 3 e-mails). So the check and the send happen while
 * holding a LOCK for that event, kept in the shared cache (MySQL), which only one worker can hold.
 */
class SendOrderConfirmationEmail
{
    /**
     * @param  array<string, mixed>  $event  the decoded message body
     * @return bool true = e-mail sent; false = skipped, this event is (being) e-mailed by another copy
     */
    public function __invoke(array $event): bool
    {
        $this->validate($event);

        $eventId = $event['event_id'];
        $sentKey = 'order-email-sent:'.$eventId;

        // Atomic: of all workers asking at the same moment, exactly ONE gets the lock.
        // 120 s: longer than any SMTP attempt; if a worker dies holding it, it frees itself.
        $lock = Cache::lock('order-email-lock:'.$eventId, 120);
        if (! $lock->get()) {
            // Another worker is sending this very event right now. Its own copy of the message
            // is retried if that fails, so this duplicate can safely be dropped.
            return false;
        }

        try {
            // Checked INSIDE the lock: nobody can be between "check" and "remember" now.
            if (Cache::has($sentKey)) {
                return false;
            }

            $order = $event['order'];

            // Real SMTP delivery (Docker: MAIL_* variables). Any failure throws → the worker retries.
            Mail::to($order['customer']['email'], $order['customer']['name'])
                ->send(new OrderConfirmation($order));

            Cache::put($sentKey, true, now()->addDays(7));

            return true;
        } finally {
            $lock->release();
        }
    }

    /** @param array<string, mixed> $event */
    private function validate(array $event): void
    {
        $validator = Validator::make($event, [
            'event_id' => ['required', 'string'],
            'type' => ['required', 'in:'.OrderEvents::PLACED],
            'order.id' => ['required', 'integer'],
            'order.total' => ['required'],
            'order.items' => ['required', 'array', 'min:1'],
            'order.customer.name' => ['required', 'string'],
            'order.customer.email' => ['required', 'email'],
        ]);

        if ($validator->fails()) {
            throw new InvalidMessage('Invalid order.placed message: '.$validator->errors()->first());
        }
    }
}
