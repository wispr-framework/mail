<?php

declare(strict_types=1);

namespace Wispr\Mail\Transport;

use Wispr\Mail\Address;
use Wispr\Mail\MailException;
use Wispr\Mail\Mailer;
use Wispr\Mail\Message;

/**
 * The real transport: Symfony Mailer, bound through its DSN factory.
 *
 * Symfony owns SMTP, TLS, MIME and DKIM. This class owns two things: turning a
 * Message into an Email, and translating a failure into a code and a fix. The
 * library is optional at runtime — `Log` must work in a checkout with no
 * `composer install` — so every one of its classes is named by string and
 * resolved after an `available()` check, never referenced as a type.
 */
final class Symfony implements Mailer
{
    /** Symfony's facade: Mailer(TransportInterface $transport). */
    private const MAILER = 'Symfony\\Component\\Mailer\\Mailer';

    /** Symfony's DSN factory: Transport::fromDsn(string $dsn). */
    private const TRANSPORT = 'Symfony\\Component\\Mailer\\Transport';

    /** The message object it sends; our Message is a port value, not an Email. */
    private const EMAIL = 'Symfony\\Component\\Mailer\\Email';

    /** @var \Closure(Message): void */
    private readonly \Closure $send;

    /**
     * @param string      $dsn  smtp://user:pass@host:port, smtps://..., or null://null in tests
     * @param string|null $from default sender, used when the message carries none
     */
    public function __construct(string $dsn, ?string $from = null)
    {
        if (!self::available()) {
            throw MailException::libraryMissing();
        }

        $this->send = self::bridge(self::mailer($dsn), $from === null ? null : new Address($from));
    }

    /** Whether the optional library is installed. Checked before any DSN is parsed. */
    public static function available(): bool
    {
        return class_exists(self::MAILER) && class_exists(self::TRANSPORT) && class_exists(self::EMAIL);
    }

    public function send(Message $message): void
    {
        // Refused before the library opens a socket: the recipient rule belongs
        // to the port, not to Symfony, and it holds for every transport.
        $message->recipient();

        try {
            ($this->send)($message);
        } catch (MailException $e) {
            throw $e;
        } catch (\Throwable $e) {
            throw MailException::transport($e->getMessage(), $e);
        }
    }

    /**
     * Builds `new Mailer(Transport::fromDsn($dsn))` without naming either class
     * as a type, so a missing library is a caught failure and not a fatal.
     */
    private static function mailer(string $dsn): mixed
    {
        $dsn = trim($dsn);

        if (preg_match('#^[a-z][a-z0-9+.\-]*://#i', $dsn) !== 1) {
            throw MailException::transport(sprintf('"%s" is not a mailer DSN', $dsn));
        }

        try {
            return self::instantiate(self::MAILER, [self::staticCall(self::TRANSPORT, 'fromDsn', [$dsn])]);
        } catch (\Throwable $e) {
            throw MailException::transport(
                sprintf('the DSN "%s" could not be opened (%s)', $dsn, $e->getMessage()),
                $e,
            );
        }
    }

    /**
     * The conversion, in one place: the only thing this class knows about an
     * Email. A text part is derived from the HTML when the caller sent none, so
     * a client that refuses HTML still has something to read.
     *
     * @return \Closure(Message): void
     */
    private static function bridge(mixed $mailer, ?Address $defaultFrom): \Closure
    {
        return static function (Message $message) use ($mailer, $defaultFrom): void {
            $recipient = $message->recipient();
            $email = self::instantiate(self::EMAIL);

            $email->subject($message->subject);
            $email->to($recipient->email);

            if ($message->html !== '') {
                $email->html($message->html);
            }

            $email->text($message->text === '' && $message->html !== ''
                ? strip_tags($message->html)
                : $message->text);

            $sender = $message->from ?? $defaultFrom;

            if ($sender !== null) {
                $email->from($sender->email);
            }

            $mailer->send($email);
        };
    }

    /**
     * @param list<mixed> $arguments
     */
    private static function instantiate(string $class, array $arguments = []): mixed
    {
        return new $class(...$arguments);
    }

    /**
     * @param list<mixed> $arguments
     */
    private static function staticCall(string $class, string $method, array $arguments): mixed
    {
        return $class::$method(...$arguments);
    }
}
