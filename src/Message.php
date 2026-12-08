<?php

declare(strict_types=1);

namespace Wispr\Mail;

/**
 * An outgoing message, immutable: every setter returns a new instance.
 *
 * No template engine and no attachments in v1. A message is what a handler has
 * already computed — an array of values that a template engine would only put
 * back together — so the port stays a value, not a renderer.
 *
 * `$message->to` is the Address, `to()` is the setter that builds the next
 * message. Properties and methods have separate names in PHP, which lets the
 * getter and the fluent setter read the same.
 */
final readonly class Message
{
    public function __construct(
        public ?Address $to = null,
        public ?Address $from = null,
        public string $subject = '',
        public string $text = '',
        public string $html = '',
    ) {
    }

    public function to(string $email, ?string $name = null): self
    {
        return new self(new Address($email, $name), $this->from, $this->subject, $this->text, $this->html);
    }

    public function from(string $email, ?string $name = null): self
    {
        return new self($this->to, new Address($email, $name), $this->subject, $this->text, $this->html);
    }

    public function subject(string $subject): self
    {
        return new self($this->to, $this->from, self::header($subject), $this->text, $this->html);
    }

    public function text(string $text): self
    {
        return new self($this->to, $this->from, $this->subject, $text, $this->html);
    }

    public function html(string $html): self
    {
        return new self($this->to, $this->from, $this->subject, $this->text, $html);
    }

    /** The recipient, or a refusal: a transport never sends an unaddressed message. */
    public function recipient(): Address
    {
        return $this->to ?? throw MailException::missingRecipient();
    }

    /** Bytes, not characters: a log line reports what the wire would carry. */
    public function bodyLength(): int
    {
        return strlen($this->text) + strlen($this->html);
    }

    /**
     * The subject is written into a header, so a line break would start a new
     * one. Refusing is louder than quietly folding it into a space.
     */
    private static function header(string $subject): string
    {
        if (strpbrk($subject, "\r\n\0") !== false) {
            throw MailException::headerValue($subject, 'subject');
        }

        return trim($subject);
    }
}
