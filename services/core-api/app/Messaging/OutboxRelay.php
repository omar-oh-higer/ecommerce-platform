<?php

namespace App\Messaging;

use App\Models\OutboxMessage;

/**
 * Moves events from the outbox table to RabbitMQ (used by `php artisan outbox:relay`).
 *
 * Kept apart from the command (which owns the RabbitMQ connection) so it can be tested
 * without a broker: the test passes its own $publish function.
 */
class OutboxRelay
{
    /**
     * Publish the waiting events, oldest first.
     *
     * Each row is marked published only AFTER $publish returned (= the broker confirmed it).
     * If $publish throws, the row stays unpublished and is sent again next time. So a message
     * may, rarely, be sent twice (crash between publish and save) but never lost
     * ("at-least-once" delivery). That is why every message has an event_id.
     *
     * @param  callable(OutboxMessage): void  $publish
     * @return int how many were published
     */
    public function relayPending(callable $publish, int $limit = 100): int
    {
        $pending = OutboxMessage::query()
            ->whereNull('published_at')
            ->orderBy('id')
            ->limit($limit)
            ->get();

        foreach ($pending as $message) {
            $publish($message);
            $message->forceFill(['published_at' => now()])->save();
        }

        return $pending->count();
    }

    /** Delete rows published more than $days days ago (they are only kept for debugging). */
    public function prune(int $days): int
    {
        return OutboxMessage::query()
            ->whereNotNull('published_at')
            ->where('published_at', '<', now()->subDays($days))
            ->delete();
    }
}
