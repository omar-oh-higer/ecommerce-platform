<?php

namespace App\Messaging;

use RuntimeException;

/**
 * The message itself is broken (bad JSON, missing fields, unknown type).
 * Retrying cannot fix it, so it goes straight to the DLQ instead of being retried.
 */
class InvalidMessage extends RuntimeException {}
