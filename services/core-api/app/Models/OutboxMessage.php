<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;

/**
 * An event waiting in the outbox table until the relay publishes it to RabbitMQ.
 *
 * @property string $event_id
 * @property string $type
 * @property array<string, mixed> $payload
 */
#[Fillable(['event_id', 'type', 'payload', 'published_at'])]
class OutboxMessage extends Model
{
    // Rows are written once and only get "published_at" later: no updated_at column.
    public const UPDATED_AT = null;

    protected function casts(): array
    {
        return [
            'payload' => 'array',
            'created_at' => 'datetime',
            'published_at' => 'datetime',
        ];
    }

    /**
     * Store an event. Call it INSIDE the transaction that changes the data,
     * so the event exists exactly when the change exists.
     *
     * @param  string  $type  "order.placed", "order.status_changed", ... (becomes the routing key)
     * @param  array<string, mixed>  $data
     */
    public static function record(string $type, array $data): self
    {
        $eventId = (string) Str::uuid();

        return self::create([
            'event_id' => $eventId,
            'type' => $type,
            // Every message has the same envelope: who/what/when + the event's own data.
            'payload' => [
                'event_id' => $eventId,
                'type' => $type,
                'occurred_at' => now()->toIso8601String(),
                ...$data,
            ],
        ]);
    }
}
