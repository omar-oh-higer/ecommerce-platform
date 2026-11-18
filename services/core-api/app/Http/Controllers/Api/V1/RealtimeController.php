<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;

class RealtimeController extends Controller
{
    /**
     * Live updates: how to connect
     *
     * Everything an app needs to open the WebSocket. The key is public (like a Pusher key):
     * it only identifies the app. Listening to a channel still requires a signature from
     * `POST /api/v1/broadcasting/auth`, which needs a valid JWT and the right permission.
     *
     * Protocol: Pusher channels protocol 7, served by Laravel Reverb behind nginx.
     *
     * 1. Open `ws://<host>:8000/app/{key}?protocol=7` and wait for `pusher:connection_established` (gives `socket_id`).
     * 2. `POST /api/v1/broadcasting/auth` with `{"socket_id": "...", "channel_name": "private-orders.5"}` and the Bearer token → `{"auth": "..."}`.
     * 3. Send `{"event": "pusher:subscribe", "data": {"channel": "private-orders.5", "auth": "..."}}`.
     *
     * Channels: `private-orders.{id}` (the order's owner: `order.status_changed`),
     * `private-admin.orders` (administrators: `order.placed`, `order.status_changed`).
     *
     * @group Live updates
     *
     * @unauthenticated
     *
     * @response 200 {"data": {"protocol": "pusher", "key": "shop-key", "path": "/app/shop-key", "auth_endpoint": "/api/v1/broadcasting/auth", "channels": {"order": "private-orders.{id}", "admin": "private-admin.orders"}}}
     */
    public function config(): JsonResponse
    {
        $key = (string) config('broadcasting.connections.reverb.key');

        return response()->json([
            'data' => [
                'protocol' => 'pusher',
                'key' => $key,
                'path' => "/app/{$key}",
                'auth_endpoint' => '/api/v1/broadcasting/auth',
                'channels' => [
                    'order' => 'private-orders.{id}',
                    'admin' => 'private-admin.orders',
                ],
            ],
        ]);
    }
}
