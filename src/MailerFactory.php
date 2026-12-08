<?php

declare(strict_types=1);

namespace Wispr\Mail;

use Wispr\Mail\Transport\Log;
use Wispr\Mail\Transport\Symfony;

/**
 * The two constructors an application actually writes.
 *
 * They live here rather than on the interface: a static factory on `Mailer`
 * would force every transport to implement both, and `Log::smtp()` returning a
 * Symfony transport is a lie the type system would have to carry.
 */
final class MailerFactory
{
    /** Development and tests: no dependency, no network, one line per message. */
    public static function log(string $path): Mailer
    {
        return new Log($path);
    }

    /**
     * Production, or a test that wants Symfony's own DSN handling.
     *
     * @param string      $dsn  smtp://user:pass@host:port, smtps://..., null://null
     * @param string|null $from default sender for messages that carry none
     */
    public static function smtp(string $dsn, ?string $from = null): Mailer
    {
        return new Symfony($dsn, $from);
    }
}
