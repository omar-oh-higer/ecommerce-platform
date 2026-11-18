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
 */
class SendOrderConfirmationEmail
{
    /** @param array<string, mixed> $event the decoded message body */
    public function __invoke(array $event): void
    {
        $this->validate($event);

        // RabbitMQ delivers "at least once": in rare cases (a crash right after sending, before the ack)
        // the same message comes twice. Remember which events were already e-mailed, so the customer
        // does not get the same e-mail twice.
        $sentKey = 'order-email-sent:'.$event['event_id'];
        if (Cache::has($sentKey)) {
            return;
        }

        $order = $event['order'];

        // Real SMTP delivery (Docker: MAIL_* variables). Any failure throws → the worker retries.
        Mail::to($order['customer']['email'], $order['customer']['name'])
            ->send(new OrderConfirmation($order));

        Cache::put($sentKey, true, now()->addDays(7));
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
