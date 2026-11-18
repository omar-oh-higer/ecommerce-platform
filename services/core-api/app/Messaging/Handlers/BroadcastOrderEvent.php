<?php

namespace App\Messaging\Handlers;

use App\Messaging\InvalidMessage;
use App\Messaging\OrderEvents;
use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Support\Facades\Broadcast;

/**
 * The realtime-bridge's job for one order event: push it to the open WebSocket connections.
 *
 * Two private channels (routes/channels.php decides who may subscribe):
 *   - "admin.orders"   administrators only: every new order and every status change (live dashboard).
 *   - "orders.{id}"    the order's owner only: the status of THAT order (live tracking page).
 *
 * Each channel only gets the fields its audience needs: the customer's channel never receives
 * another customer's data, and the admin channel gets the summary the order table shows.
 */
class BroadcastOrderEvent
{
    /** @param array<string, mixed> $event the decoded message body */
    public function __invoke(array $event): void
    {
        $order = $event['order'] ?? null;
        if (! is_array($order) || ! isset($order['id'])) {
            throw new InvalidMessage('Order event without an order id.');
        }

        // Laravel's broadcaster (driver "reverb") sends one HTTP request to the Reverb server,
        // which forwards the event to every client subscribed to those channels.
        $broadcaster = Broadcast::connection();

        match ($event['type'] ?? null) {
            OrderEvents::PLACED => $broadcaster->broadcast(
                [new PrivateChannel('admin.orders')],
                OrderEvents::PLACED,
                [
                    'id' => $order['id'],
                    'status' => $order['status'],
                    'total' => $order['total'],
                    'items_count' => $order['items_count'] ?? null,
                    'customer' => ['name' => $order['customer']['name'] ?? null],
                    'created_at' => $order['created_at'] ?? null,
                ],
            ),

            OrderEvents::STATUS_CHANGED => $broadcaster->broadcast(
                [new PrivateChannel("orders.{$order['id']}"), new PrivateChannel('admin.orders')],
                OrderEvents::STATUS_CHANGED,
                [
                    'id' => $order['id'],
                    'status' => $order['status'],
                    'previous_status' => $order['previous_status'] ?? null,
                    'updated_at' => $order['updated_at'] ?? null,
                ],
            ),

            default => throw new InvalidMessage('Unknown event type: '.json_encode($event['type'] ?? null)),
        };
    }
}
