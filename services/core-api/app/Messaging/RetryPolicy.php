<?php

namespace App\Messaging;

use Throwable;

/**
 * What the e-mail worker does with a message that failed.
 *
 *  - RETRY: a temporary problem (mail server down, network...) and attempts are left:
 *           the message waits in the retry queue, then is tried again.
 *  - DEAD:  it can never work (broken message) or every attempt failed:
 *           the message goes to the DLQ so it is not lost and does not block the others.
 */
enum RetryPolicy: string
{
    case Retry = 'retry';
    case Dead = 'dead';

    /** @param int $attempt the attempt that just failed (1 = first try) */
    public static function decide(int $attempt, int $maxAttempts, Throwable $error): self
    {
        if ($error instanceof InvalidMessage) {
            return self::Dead;
        }

        return $attempt < $maxAttempts ? self::Retry : self::Dead;
    }
}
