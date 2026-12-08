<?php

declare(strict_types=1);

namespace Wispr\Mail;

/**
 * One email address, checked once, at the edge where a request would deliver it.
 *
 * A mail header is written by concatenation, so a line break in an address is a
 * header injection, not a formatting quirk. The check happens here and nowhere
 * else: a transport can trust an Address.
 */
final readonly class Address
{
    /** Anything that could end a header, start a new one, or smuggle a second address. */
    private const FORBIDDEN = ["\r", "\n", "\0", ',', '<', '>', ';', '"'];

    public string $email;

    public ?string $name;

    public function __construct(string $email, ?string $name = null)
    {
        $email = trim($email);

        if ($email === '') {
            throw MailException::recipient($email, 'it is empty');
        }

        if (strpbrk($email, implode('', self::FORBIDDEN)) !== false) {
            throw MailException::recipient($email, 'it contains a character that ends or forges a header');
        }

        $at = strpos($email, '@');

        if ($at === false || $at === 0 || $at === strlen($email) - 1) {
            throw MailException::recipient($email, 'it is not local@domain');
        }

        if (strpos($email, '@', $at + 1) !== false) {
            throw MailException::recipient($email, 'it contains more than one @');
        }

        $this->email = $email;
        $this->name = $name === null ? null : self::name($name);
    }

    /** `Ada Lovelace <ada@example.com>`, the shape a log line and a header both read well. */
    public function label(): string
    {
        return $this->name === null || $this->name === ''
            ? $this->email
            : sprintf('%s <%s>', $this->name, $this->email);
    }

    private static function name(string $name): string
    {
        $name = trim($name);

        if (strpbrk($name, implode('', self::FORBIDDEN)) !== false) {
            throw MailException::recipient($name, 'the display name contains a header-breaking character');
        }

        return $name;
    }
}
