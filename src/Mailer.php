<?php

declare(strict_types=1);

namespace Wispr\Mail;

/**
 * The port.
 *
 * An application type-hints this interface and nothing else, so switching from
 * the log transport in development to SMTP in production is one line in the
 * bootstrap, not a change in a handler.
 */
interface Mailer
{
    /**
     * @throws MailException E_MAIL_RECIPIENT when the message has no usable address,
     *                       E_MAIL_TRANSPORT when the transport could not hand it over
     */
    public function send(Message $message): void;
}
