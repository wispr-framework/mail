<?php

declare(strict_types=1);

namespace Wispr\Mail\Transport;

use Wispr\Mail\Mailer;
use Wispr\Mail\Message;

/**
 * The development transport: one line per message in a file, or in the error log
 * when the file cannot be written.
 *
 * It records who the mail was for, what it was about and how much body it
 * carried — never the body itself. A dev machine that logs password-reset links
 * is a dev machine leaking them into a log that outlives the request.
 */
final class Log implements Mailer
{
    private const SUBJECT_LIMIT = 120;

    public function __construct(private readonly string $path)
    {
    }

    public function send(Message $message): void
    {
        $this->write($this->line($message));
    }

    private function line(Message $message): string
    {
        $recipient = $message->recipient();

        return sprintf(
            '%s to=%s from=%s subject="%s" text=%d html=%d',
            date('c'),
            $recipient->label(),
            $message->from?->label() ?? '-',
            self::oneLine($message->subject),
            strlen($message->text),
            strlen($message->html),
        );
    }

    /**
     * A log line is one line. The message object already refuses a line break in
     * a header; this is the second belt, for callers holding an older object.
     */
    private static function oneLine(string $value): string
    {
        $value = str_replace(["\r", "\n", "\0"], ' ', $value);

        if (strlen($value) > self::SUBJECT_LIMIT) {
            $value = substr($value, 0, self::SUBJECT_LIMIT) . '...';
        }

        return $value;
    }

    /**
     * A path is a sink, not a contract: a directory that cannot be created (no
     * permission, a read-only container) must not fail the request that sent the
     * mail. The line goes to the error log instead, and the developer still sees
     * it.
     */
    private function write(string $line): void
    {
        $directory = dirname($this->path);

        if ($directory !== '' && !is_dir($directory)) {
            @mkdir($directory, 0o775, true);
        }

        $written = is_dir($directory)
            && @file_put_contents($this->path, $line . "\n", FILE_APPEND | LOCK_EX) !== false;

        if (!$written) {
            error_log($line);
        }
    }
}
