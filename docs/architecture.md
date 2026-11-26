# Architecture

```
Flutter (mobile, dashboard) --REST /api/v1--> nginx (load balancer) --> Laravel core-api-1/2/3 --gRPC--> .NET (inventory-service)
        ▲                                         |                              |
        | WebSocket                             MySQL (+ outbox)            PostgreSQL
        |                                         |
     reverb <── realtime-bridge <── RabbitMQ <── outbox-relay
                                       └──> email-worker ×3 ──SMTP──> mail service
```

- **core-api (Laravel):** users & roles (JWT), products, orders, notifications.
- **inventory-service (.NET gRPC):** stock quantities and reservations. Owns its own database.
- **Contract:** `proto/inventory.proto` is the only way the two services talk.

## Contract operations

| RPC | Purpose |
|---|---|
| `GetStock` / `GetStockBatch` | How many units are left |
| `ReserveStock` | Reserve all items of an order in one call (all or nothing) |
| `ReleaseStock` | Give back a reservation when the order fails or is cancelled |
| `SetStock` | Admin inventory management |

## Order flow

1. core-api generates a `reservation_id` (UUID) and calls `ReserveStock` with every item.
2. Rejected -> `409`, the order is **not** created. Inventory down/slow (deadline) -> `503`.
3. Accepted -> the order is saved in a DB transaction.
4. Saving fails -> `ReleaseStock(reservation_id)` returns the stock.

## Race condition

`ReserveStock` decrements with a conditional atomic update
(`quantity = quantity - n WHERE quantity >= n`) inside one transaction,
so when many orders hit the last unit at the same moment only one succeeds.

## Asynchronous processing and live updates (requirement 4)

- Placing an order or changing its status writes an event to `outbox_messages` in the same transaction.
- `outbox-relay` publishes it to the RabbitMQ topic exchange `shop.events` (routing key = event type).
- `email-worker` sends the confirmation e-mail (manual ack, retry queue, DLQ).
- `realtime-bridge` pushes it through Reverb to the private channels `orders.{id}` (owner) and `admin.orders` (admins).

Details and demos: [frontend-guide/09-async-and-realtime.md](frontend-guide/09-async-and-realtime.md).

## Scaling and load distribution (requirement 5)

- 3 app replicas (`core-api-1/2/3`) behind nginx, strategy `least_conn`; every response has `X-Served-By`.
- `app-init` prepares the app once (dependencies, keys, migrations, seed) before any replica starts.
- 3 e-mail workers share the `email.order-placed` queue; an atomic cache lock keeps it to one e-mail per order.
- Shared state lives outside the replicas (MySQL cache/sessions/queues, one storage folder, one `.env`).

Details, measurements and demos: [frontend-guide/10-scalability.md](frontend-guide/10-scalability.md).
