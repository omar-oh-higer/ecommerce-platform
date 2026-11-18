<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * The "transactional outbox": events waiting to be sent to RabbitMQ.
     *
     * A row is written in the SAME database transaction as the order itself, so either both
     * exist or neither does. The outbox-relay process then publishes the rows to RabbitMQ and
     * sets published_at. If RabbitMQ is down, rows simply wait here — no event is ever lost,
     * and the HTTP request never waits for RabbitMQ.
     */
    public function up(): void
    {
        Schema::create('outbox_messages', function (Blueprint $table) {
            $table->id();                       // also the publishing order (oldest first)
            $table->uuid('event_id')->unique(); // sent as the message id; lets consumers spot duplicates
            $table->string('type', 100);        // e.g. "order.placed" — used as the routing key
            $table->json('payload');            // the message body
            $table->timestamp('created_at')->useCurrent();
            $table->timestamp('published_at')->nullable();

            // The relay always asks "unpublished rows, oldest first".
            $table->index(['published_at', 'id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('outbox_messages');
    }
};
