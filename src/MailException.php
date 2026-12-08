<?php

declare(strict_types=1);

namespace Wispr\Mail;

/**
 * A mail failure the application can act on.
 *
 * Same rule as the kernel: a stable code and a sentence that says what to do.
 * A transport error from the library says what the socket disliked; it does not
 * tell the developer which of their own rules they broke.
 */
final class MailException extends \RuntimeException
{
    /** The message reached no transport: the DSN, the library or the socket is wrong. */
    public const TRANSPORT = 'E_MAIL_TRANSPORT';

    /** The message cannot be addressed: no recipient, or an address that is not one. */
    public const RECIPIENT = 'E_MAIL_RECIPIENT';

    public function __construct(
        public readonly string $errorCode,
        string $message,
        public readonly string $fix,
        ?\Throwable $previous = null,
    ) {
        parent::__construct($message, 0, $previous);
    }

    public static function missingRecipient(): self
    {
        return new self(
            self::RECIPIENT,
            'The message has no recipient.',
            'Call to() on the message before handing it to a transport: '
            . '(new Message())->to("guest@example.com")->subject("...")->text("...").',
        );
    }

    public static function recipient(string $address, string $reason): self
    {
        return new self(
            self::RECIPIENT,
            sprintf('"%s" is not a usable email address: %s.', $address, $reason),
            'Use a plain local@domain address. Spaces, commas, angle brackets and line breaks '
            . 'are refused here because they are how a header gets forged.',
        );
    }

    public static function headerValue(string $value, string $header): self
    {
        return new self(
            self::RECIPIENT,
            sprintf('The %s "%s" contains a line break.', $header, $value),
            'Strip CR, LF and NUL before building the message: a line break in a header value '
            . 'starts a new header and is how a message gets a forged Bcc.',
        );
    }

    public static function transport(string $reason, ?\Throwable $previous = null): self
    {
        return new self(
            self::TRANSPORT,
            sprintf('The mail transport refused the message: %s.', $reason),
            'Check the DSN (smtp://user:pass@host:port, null://null in tests) and that the '
            . 'mail server is reachable. In development use MailerFactory::log() instead.',
            $previous,
        );
    }

    public static function libraryMissing(): self
    {
        return new self(
            self::TRANSPORT,
            'The Symfony Mailer transport needs symfony/mailer, and it is not installed.',
            'Run composer require symfony/mailer, or use MailerFactory::log($path) which has no '
            . 'dependency at all.',
        );
    }
}
