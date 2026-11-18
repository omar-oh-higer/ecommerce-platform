<?php

namespace App\Messaging;

use App\Enums\OrderStatus;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\OutboxMessage;

/**
 * The order events other processes receive through RabbitMQ.
 *
 * Each message carries everything its consumers need ("event-carried state"): the e-mail worker
 * can write the e-mail without querying the database, and the event still describes the order
 * as it was at that moment, even if it changes again before the message is processed.
 */
final class OrderEvents
{
    public const PLACED = 'order.placed';

    public const STATUS_CHANGED = 'order.status_changed';

    /** A customer placed an order. Needs the order with its "items" and "user". */
    public static function placed(Order $order): OutboxMessage
    {
        return OutboxMessage::record(self::PLACED, [
            'order' => [
                'id' => $order->id,
                'status' => $order->status->value,
                'total' => (string) $order->total,
                'items_count' => $order->items->count(),
                'items' => $order->items->map(fn (OrderItem $item) => [
                    'name' => $item->product_name,
                    'quantity' => $item->quantity,
                    'unit_price' => (string) $item->unit_price,
                    'line_total' => (string) $item->line_total,
                ])->values()->all(),
                'customer' => [
                    'id' => $order->user->id,
                    'name' => $order->user->name,
                    'email' => $order->user->email,
                ],
                'created_at' => $order->created_at?->toIso8601String(),
            ],
        ]);
    }

    /** An administrator moved an order to a new status. */
    public static function statusChanged(Order $order, OrderStatus $from): OutboxMessage
    {
        return OutboxMessage::record(self::STATUS_CHANGED, [
            'order' => [
                'id' => $order->id,
                'user_id' => $order->user_id,
                'status' => $order->status->value,
                'previous_status' => $from->value,
                'updated_at' => $order->updated_at?->toIso8601String(),
            ],
        ]);
    }
}
