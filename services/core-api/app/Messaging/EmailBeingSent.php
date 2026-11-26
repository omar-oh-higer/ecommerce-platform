<?php

namespace App\Messaging;

use RuntimeException;

/**
 * Another worker holds the lock for this event: it is sending this very e-mail right now.
 *
 * This copy must NOT simply be dropped: if that other worker's send then fails, and its own
 * connection to RabbitMQ was lost meanwhile, nobody would send the e-mail. So this copy is put
 * aside for a short while (retry queue, without counting a failed attempt) and checked again:
 * by then the e-mail is either marked as sent (→ skipped) or can be sent by this worker.
 */
class EmailBeingSent extends RuntimeException {}
