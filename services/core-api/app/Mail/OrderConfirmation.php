<?php

namespace App\Mail;

use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;

/**
 * "We received your order" e-mail, sent by the e-mail worker.
 *
 * Built from the event data (a plain array), not from the database: the worker writes the
 * e-mail from the message alone, and the e-mail shows the order exactly as it was placed.
 */
class OrderConfirmation extends Mailable
{
    /** @param array<string, mixed> $order the "order" part of the order.placed event */
    public function __construct(public readonly array $order) {}

    public function envelope(): Envelope
    {
        return new Envelope(subject: "Order #{$this->order['id']} received");
    }

    public function content(): Content
    {
        // The view gets $order automatically (public property).
        return new Content(view: 'emails.order-confirmation');
    }
}
