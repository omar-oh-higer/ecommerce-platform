<?php

namespace Tests\Feature;

use App\Enums\OrderStatus;
use App\Mail\OrderConfirmation;
use App\Messaging\Handlers\BroadcastOrderEvent;
use App\Messaging\Handlers\SendOrderConfirmationEmail;
use App\Messaging\InvalidMessage;
use App\Messaging\OutboxRelay;
use App\Messaging\RetryPolicy;
use App\Models\Order;
use App\Models\OutboxMessage;
use App\Models\Product;
use App\Models\User;
use App\Services\Inventory\InventoryClient;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Broadcast;
use Illuminate\Support\Facades\Mail;
use RuntimeException;
use Tests\TestCase;

/**
 * Requirement 4 without a real broker: the outbox, the relay, the e-mail worker's logic,
 * the retry/DLQ decisions and the live-update payloads.
 */
class AsyncMessagingTest extends TestCase
{
    use RefreshDatabase;

    private function tokenFor(User $user): string
    {
        $this->app['auth']->forgetGuards();
        $this->app->forgetInstance('tymon.jwt');

        return auth('api')->login($user);
    }

    private function placeOrderAs(User $customer, int $stock = 10, int $quantity = 2)
    {
        $product = Product::factory()->create(['name' => 'Desk Lamp', 'price' => '20.00']);
        app(InventoryClient::class)->setStock($product->id, $stock);

        return $this->withToken($this->tokenFor($customer))
            ->postJson('/api/v1/orders', ['items' => [['product_id' => $product->id, 'quantity' => $quantity]]]);
    }

    /** @return array<string, mixed> a valid order.placed message body */
    private function placedEvent(array $overrides = []): array
    {
        return array_replace_recursive([
            'event_id' => 'e1f0a5a2-0000-4000-8000-000000000001',
            'type' => 'order.placed',
            'order' => [
                'id' => 7,
                'status' => 'pending',
                'total' => '40.00',
                'items_count' => 1,
                'items' => [['name' => 'Desk Lamp', 'quantity' => 2, 'unit_price' => '20.00', 'line_total' => '40.00']],
                'customer' => ['id' => 3, 'name' => 'Lina', 'email' => 'lina@example.com'],
                'created_at' => '2026-11-19T10:00:00+00:00',
            ],
        ], $overrides);
    }

    // ---- Outbox: events are saved with the data ----------------------------------

    public function test_placing_an_order_writes_an_order_placed_event_to_the_outbox(): void
    {
        $customer = User::factory()->create(['name' => 'Lina', 'email' => 'lina@example.com']);

        $orderId = $this->placeOrderAs($customer)->assertCreated()->json('data.id');

        $event = OutboxMessage::sole();
        $this->assertSame('order.placed', $event->type);
        $this->assertNull($event->published_at, 'The request itself never publishes: the relay does.');
        $this->assertSame($orderId, $event->payload['order']['id']);
        $this->assertSame('lina@example.com', $event->payload['order']['customer']['email']);
        $this->assertSame('Desk Lamp', $event->payload['order']['items'][0]['name']);
        $this->assertSame('40.00', $event->payload['order']['total']);
        $this->assertSame($event->event_id, $event->payload['event_id']);
    }

    public function test_a_refused_order_writes_no_event(): void
    {
        $this->placeOrderAs(User::factory()->create(), stock: 1, quantity: 5)->assertStatus(409);

        $this->assertSame(0, OutboxMessage::count());
    }

    public function test_changing_the_status_writes_an_order_status_changed_event(): void
    {
        $order = Order::factory()->create(['status' => OrderStatus::Pending]);

        $this->withToken($this->tokenFor(User::factory()->admin()->create()))
            ->patchJson("/api/v1/orders/{$order->id}/status", ['status' => 'confirmed'])
            ->assertOk();

        $event = OutboxMessage::sole();
        $this->assertSame('order.status_changed', $event->type);
        $this->assertSame(
            ['id' => $order->id, 'user_id' => $order->user_id, 'status' => 'confirmed', 'previous_status' => 'pending'],
            array_intersect_key($event->payload['order'], array_flip(['id', 'user_id', 'status', 'previous_status'])),
        );
    }

    // ---- Relay: outbox → RabbitMQ ------------------------------------------------------

    public function test_the_relay_publishes_oldest_first_and_marks_rows_published(): void
    {
        $first = OutboxMessage::record('order.placed', ['order' => ['id' => 1]]);
        $second = OutboxMessage::record('order.status_changed', ['order' => ['id' => 1]]);

        $published = [];
        $count = (new OutboxRelay)->relayPending(function (OutboxMessage $m) use (&$published) {
            $published[] = $m->event_id;
        });

        $this->assertSame(2, $count);
        $this->assertSame([$first->event_id, $second->event_id], $published);
        $this->assertSame(0, OutboxMessage::whereNull('published_at')->count());

        // Nothing is sent twice on the next round.
        $this->assertSame(0, (new OutboxRelay)->relayPending(fn () => $this->fail('Already published')));
    }

    public function test_when_rabbitmq_is_down_the_event_stays_in_the_outbox_and_is_sent_later(): void
    {
        $event = OutboxMessage::record('order.placed', ['order' => ['id' => 1]]);
        $relay = new OutboxRelay;

        try {
            $relay->relayPending(fn () => throw new RuntimeException('Connection refused'));
            $this->fail('The failure must reach the relay loop.');
        } catch (RuntimeException) {
        }
        $this->assertNull($event->fresh()->published_at, 'Not marked published: nothing is lost.');

        // RabbitMQ is back.
        $this->assertSame(1, $relay->relayPending(fn () => null));
        $this->assertNotNull($event->fresh()->published_at);
    }

    public function test_old_published_rows_are_pruned_but_unpublished_ones_never(): void
    {
        $old = OutboxMessage::record('order.placed', []);
        $old->forceFill(['published_at' => now()->subDays(5)])->save();
        $recent = OutboxMessage::record('order.placed', []);
        $recent->forceFill(['published_at' => now()])->save();
        $waiting = OutboxMessage::record('order.placed', []);

        $this->assertSame(1, (new OutboxRelay)->prune(3));
        $this->assertModelMissing($old);
        $this->assertModelExists($recent);
        $this->assertModelExists($waiting);
    }

    // ---- E-mail worker ----------------------------------------------------------------

    public function test_the_worker_sends_the_confirmation_email_to_the_customer(): void
    {
        Mail::fake();

        app(SendOrderConfirmationEmail::class)($this->placedEvent());

        Mail::assertSent(OrderConfirmation::class, fn (OrderConfirmation $mail) => $mail->hasTo('lina@example.com')
            && $mail->order['id'] === 7);
    }

    public function test_a_message_delivered_twice_sends_only_one_email(): void
    {
        Mail::fake();
        $handler = app(SendOrderConfirmationEmail::class);

        $handler($this->placedEvent());
        $handler($this->placedEvent());

        Mail::assertSentCount(1);
    }

    public function test_a_broken_message_is_rejected_as_invalid(): void
    {
        Mail::fake();

        $this->expectException(InvalidMessage::class);

        app(SendOrderConfirmationEmail::class)($this->placedEvent(['order' => ['customer' => ['email' => 'not-an-email']]]));
    }

    public function test_the_email_renders_the_order_lines_and_escapes_customer_data(): void
    {
        $html = (new OrderConfirmation($this->placedEvent(['order' => ['customer' => ['name' => '<script>x</script>']]])['order']))->render();

        $this->assertStringContainsString('Order #7', $html);
        $this->assertStringContainsString('Desk Lamp', $html);
        $this->assertStringContainsString('40.00', $html);
        $this->assertStringNotContainsString('<script>', $html);
    }

    public function test_retry_policy_retries_temporary_failures_then_sends_to_the_dlq(): void
    {
        $smtpDown = new RuntimeException('Connection could not be established with host mailpit');

        $this->assertSame(RetryPolicy::Retry, RetryPolicy::decide(1, 5, $smtpDown));
        $this->assertSame(RetryPolicy::Retry, RetryPolicy::decide(4, 5, $smtpDown));
        $this->assertSame(RetryPolicy::Dead, RetryPolicy::decide(5, 5, $smtpDown));
        // A broken message never gets better: straight to the DLQ.
        $this->assertSame(RetryPolicy::Dead, RetryPolicy::decide(1, 5, new InvalidMessage('bad')));
    }

    // ---- Realtime bridge: what is pushed to which channel --------------------------------

    /** Replaces the real broadcaster and records what would be sent to Reverb. */
    private function fakeBroadcaster(): object
    {
        $fake = new class
        {
            public array $sent = [];

            public function broadcast(array $channels, $event, array $payload = []): void
            {
                $this->sent[] = [array_map('strval', $channels), $event, $payload];
            }
        };
        Broadcast::shouldReceive('connection')->andReturn($fake);

        return $fake;
    }

    public function test_a_new_order_is_pushed_to_the_admin_channel_only(): void
    {
        $fake = $this->fakeBroadcaster();

        app(BroadcastOrderEvent::class)($this->placedEvent());

        [$channels, $event, $payload] = $fake->sent[0];
        $this->assertSame(['private-admin.orders'], $channels);
        $this->assertSame('order.placed', $event);
        $this->assertSame(7, $payload['id']);
        $this->assertSame('Lina', $payload['customer']['name']);
    }

    public function test_a_status_change_is_pushed_to_the_order_channel_and_the_admin_channel(): void
    {
        $fake = $this->fakeBroadcaster();

        app(BroadcastOrderEvent::class)([
            'type' => 'order.status_changed',
            'order' => ['id' => 7, 'user_id' => 3, 'status' => 'confirmed', 'previous_status' => 'pending', 'updated_at' => null],
        ]);

        [$channels, $event, $payload] = $fake->sent[0];
        $this->assertSame(['private-orders.7', 'private-admin.orders'], $channels);
        $this->assertSame('order.status_changed', $event);
        $this->assertSame('confirmed', $payload['status']);
        $this->assertArrayNotHasKey('user_id', $payload);
    }

    public function test_an_unknown_event_type_is_rejected(): void
    {
        $this->fakeBroadcaster();

        $this->expectException(InvalidMessage::class);

        app(BroadcastOrderEvent::class)(['type' => 'order.deleted', 'order' => ['id' => 1]]);
    }
}
