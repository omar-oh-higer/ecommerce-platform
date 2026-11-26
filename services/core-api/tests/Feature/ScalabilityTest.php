<?php

namespace Tests\Feature;

use App\Mail\OrderConfirmation;
use App\Messaging\EmailBeingSent;
use App\Messaging\Handlers\SendOrderConfirmationEmail;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Mail;
use Symfony\Component\Mailer\Exception\TransportExceptionInterface;
use Tests\TestCase;

/**
 * Requirement 5: what the app itself must do to run as several replicas with several workers.
 * (The load balancing and failover are nginx's job: proven with scripts/loadtest.sh.)
 */
class ScalabilityTest extends TestCase
{
    use RefreshDatabase;

    // ---- Which replica answered ------------------------------------------------------

    public function test_every_response_says_which_replica_answered(): void
    {
        $this->getJson('/api/v1')->assertOk()->assertHeader('X-Served-By', gethostname());

        // Also errors: a 404 or 401 was answered by a replica too.
        $this->getJson('/api/v1/products/999999')->assertNotFound()->assertHeader('X-Served-By');
        $this->getJson('/api/v1/orders')->assertUnauthorized()->assertHeader('X-Served-By');
    }

    public function test_a_browser_is_allowed_to_read_the_replica_header(): void
    {
        // The web dashboard runs on another origin: without this the browser hides the header.
        $this->getJson('/api/v1', ['Origin' => 'http://localhost:5050'])
            ->assertOk()
            ->assertHeader('Access-Control-Allow-Origin', '*')
            ->assertHeader('Access-Control-Expose-Headers', 'X-Served-By');
    }

    // ---- Exactly one e-mail with 3 workers -------------------------------------------

    /** @return array<string, mixed> */
    private function placedEvent(): array
    {
        return [
            'event_id' => 'aaaaaaaa-0000-4000-8000-000000000042',
            'type' => 'order.placed',
            'order' => [
                'id' => 42,
                'total' => '10.00',
                'items' => [['name' => 'Mug', 'quantity' => 1, 'unit_price' => '10.00', 'line_total' => '10.00']],
                'customer' => ['id' => 1, 'name' => 'Lina', 'email' => 'lina@example.com'],
            ],
        ];
    }

    public function test_the_worker_that_sends_reports_it(): void
    {
        Mail::fake();

        $this->assertTrue(app(SendOrderConfirmationEmail::class)($this->placedEvent()));

        Mail::assertSentCount(1);
    }

    public function test_while_another_worker_is_still_sending_the_same_event_this_copy_is_not_dropped(): void
    {
        Mail::fake();

        // Another worker holds the lock for this event (it is sending it right now, not done yet).
        $lock = Cache::lock('order-email-lock:'.$this->placedEvent()['event_id'], 120);
        $this->assertTrue($lock->get());

        try {
            app(SendOrderConfirmationEmail::class)($this->placedEvent());
            $this->fail('A copy of an e-mail still being sent must be looked at again, not dropped.');
        } catch (EmailBeingSent) {
        }
        Mail::assertNothingSent();

        // The other worker's send FAILED: it releases the lock without marking the e-mail as sent.
        $lock->release();

        // When this copy comes back from the retry queue, it sends the e-mail: nothing is lost.
        $this->assertTrue(app(SendOrderConfirmationEmail::class)($this->placedEvent()));
        Mail::assertSentCount(1);
    }

    public function test_a_copy_arriving_while_the_lock_is_held_but_the_email_is_already_sent_is_skipped(): void
    {
        Mail::fake();
        $handler = app(SendOrderConfirmationEmail::class);
        $this->assertTrue($handler($this->placedEvent()));

        $lock = Cache::lock('order-email-lock:'.$this->placedEvent()['event_id'], 120);
        $this->assertTrue($lock->get());

        $this->assertFalse($handler($this->placedEvent()));
        Mail::assertSentCount(1);
        $lock->release();
    }

    public function test_the_lock_is_released_after_sending_so_a_later_duplicate_sees_it_was_sent(): void
    {
        Mail::fake();
        $handler = app(SendOrderConfirmationEmail::class);

        $this->assertTrue($handler($this->placedEvent()));
        $this->assertFalse($handler($this->placedEvent()), 'Duplicate after the first finished: skipped.');

        Mail::assertSent(OrderConfirmation::class, 1);
    }

    public function test_the_lock_is_released_when_sending_fails_so_the_retry_can_send(): void
    {
        $handler = app(SendOrderConfirmationEmail::class);

        // First attempt: a real SMTP connection to a port where nothing listens (mail server down).
        config(['mail.default' => 'smtp', 'mail.mailers.smtp.host' => '127.0.0.1', 'mail.mailers.smtp.port' => 1]);
        app('mail.manager')->forgetMailers();
        try {
            $handler($this->placedEvent());
            $this->fail('The failure must reach the worker (→ retry queue).');
        } catch (TransportExceptionInterface) {
        }

        // The retry gets the lock again (it was released) and sends.
        Mail::fake();
        $this->assertTrue($handler($this->placedEvent()));
        Mail::assertSentCount(1);
    }

    // ---- Load-test accounts -----------------------------------------------------------

    public function test_load_test_customers_are_created_once(): void
    {
        $this->artisan('loadtest:users', ['--count' => 3])->assertSuccessful();
        $this->artisan('loadtest:users', ['--count' => 3])->assertSuccessful();

        $this->assertSame(3, User::where('email', 'like', 'loadtest%@shop.test')->count());
        $this->assertFalse(User::where('email', 'loadtest1@shop.test')->sole()->isAdmin());
    }
}
