<?php

use App\Models\Order;
use App\Models\User;
use Illuminate\Support\Facades\Broadcast;

/*
|--------------------------------------------------------------------------
| Who may listen to which live channel (requirement 4)
|--------------------------------------------------------------------------
|
| Both channels are PRIVATE: the WebSocket server (Reverb) refuses a subscription unless the
| app signs it. To get that signature the app calls POST /api/v1/broadcasting/auth with its
| JWT (see bootstrap/app.php). Laravel then:
|   1. authenticates the JWT (auth:api)        → no / bad token = 401;
|   2. runs the matching rule below            → false = 403, no signature, no subscription;
|   3. returns {"auth": "<key>:<HMAC signature>"} that Reverb checks with the shared secret.
|
| A client cannot fake the signature: it needs REVERB_APP_SECRET, which never leaves the server.
*/

// Live tracking page: ONLY the customer who owns the order. Not another customer, not a guest.
// ($orderId arrives as text; a non-number such as "orders.abc" simply matches no order → 403.)
Broadcast::channel('orders.{orderId}', function (User $user, string $orderId) {
    return ctype_digit($orderId)
        && Order::whereKey((int) $orderId)->where('user_id', $user->id)->exists();
}, ['guards' => ['api']]);

// Live admin dashboard: administrators only.
Broadcast::channel('admin.orders', function (User $user) {
    return $user->isAdmin();
}, ['guards' => ['api']]);
