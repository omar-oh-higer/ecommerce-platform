<?php

namespace Tests\Feature;

use App\Models\Order;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Requirement 4, permissions: identity and permission are checked before subscribing to
 * either live channel. Without the signature from /broadcasting/auth Reverb refuses the subscription.
 */
class RealtimeChannelTest extends TestCase
{
    use RefreshDatabase;

    private const URL = '/api/v1/broadcasting/auth';

    private function tokenFor(User $user): string
    {
        $this->app['auth']->forgetGuards();
        $this->app->forgetInstance('tymon.jwt');

        return auth('api')->login($user);
    }

    private function authorize(?User $user, string $channel)
    {
        $request = $user ? $this->withToken($this->tokenFor($user)) : $this;

        return $request->postJson(self::URL, ['socket_id' => '1234.5678', 'channel_name' => $channel]);
    }

    public function test_the_connection_settings_are_public(): void
    {
        $this->getJson('/api/v1/realtime')
            ->assertOk()
            ->assertJsonPath('data.protocol', 'pusher')
            ->assertJsonPath('data.key', config('broadcasting.connections.reverb.key'))
            ->assertJsonPath('data.auth_endpoint', self::URL)
            ->assertJsonMissingPath('data.secret');
    }

    // ---- Order tracking channel ------------------------------------------------------

    public function test_the_owner_may_follow_their_order(): void
    {
        $order = Order::factory()->create();

        $auth = $this->authorize($order->user, "private-orders.{$order->id}")->assertOk()->json('auth');

        // "<key>:<HMAC-SHA256 of socket_id:channel>" — exactly what Reverb verifies.
        $expected = config('broadcasting.connections.reverb.key').':'.hash_hmac(
            'sha256', "1234.5678:private-orders.{$order->id}", config('broadcasting.connections.reverb.secret'));
        $this->assertSame($expected, $auth);
    }

    public function test_another_customer_cannot_follow_the_order(): void
    {
        $order = Order::factory()->create();

        $this->authorize(User::factory()->create(), "private-orders.{$order->id}")
            ->assertForbidden()
            ->assertJsonPath('error.code', 'FORBIDDEN')
            ->assertJsonMissingPath('auth');
    }

    public function test_an_admin_does_not_get_the_customers_order_channel(): void
    {
        $order = Order::factory()->create();

        // Admins follow every order on their own channel; this one is the customer's.
        $this->authorize(User::factory()->admin()->create(), "private-orders.{$order->id}")->assertForbidden();
    }

    public function test_a_missing_or_malformed_order_channel_is_refused(): void
    {
        $user = User::factory()->create();

        $this->authorize($user, 'private-orders.999999')->assertForbidden();
        $this->authorize($user, 'private-orders.abc')->assertForbidden();
    }

    public function test_without_a_token_nobody_can_subscribe(): void
    {
        $order = Order::factory()->create();

        $this->authorize(null, "private-orders.{$order->id}")
            ->assertUnauthorized()
            ->assertJsonPath('error.code', 'UNAUTHENTICATED');
        $this->authorize(null, 'private-admin.orders')->assertUnauthorized();
    }

    // ---- Admin dashboard channel -----------------------------------------------------

    public function test_an_admin_may_listen_to_the_admin_channel(): void
    {
        $this->authorize(User::factory()->admin()->create(), 'private-admin.orders')
            ->assertOk()
            ->assertJsonStructure(['auth']);
    }

    public function test_a_customer_cannot_listen_to_the_admin_channel(): void
    {
        $this->authorize(User::factory()->create(), 'private-admin.orders')->assertForbidden();
    }

    public function test_an_unknown_channel_is_refused(): void
    {
        $this->authorize(User::factory()->admin()->create(), 'private-users.1')->assertForbidden();
    }
}
