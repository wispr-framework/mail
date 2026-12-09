<?php

declare(strict_types=1);

namespace Wispr\Mail\Transport;

use Wispr\Mail\Mailer;
use Wispr\Mail\Message;

/**
 * The development mailbox: every message written to disk, body included, so a
 * reset link or a magic link can be clicked without an SMTP server.
 *
 * The Log transport deliberately records no body, because a log outlives the
 * request and leaks whatever it contains. A mailbox is the opposite trade: it
 * keeps the body because reading it is the whole point, in a directory that is
 * gitignored, on a machine that is not a server. Use it in development.
 *
 * One `.eml` per message — the format every mail client and every editor
 * understands — plus a `.json` sidecar so a viewer never has to parse MIME.
 */
final class Mailbox implements Mailer
{
    public function __construct(private readonly string $directory)
    {
        if (!is_dir($directory) && !mkdir($directory, 0o775, true) && !is_dir($directory)) {
            throw new \RuntimeException('Cannot create the mailbox directory: ' . $directory);
        }
    }

    public function send(Message $message): void
    {
        $recipient = $message->recipient();
        $id = gmdate('Ymd-His') . '-' . bin2hex(random_bytes(3));
        $date = gmdate('D, d M Y H:i:s') . ' +0000';

        $headers = [
            'Date: ' . $date,
            'From: ' . ($message->from?->label() ?? 'Wispr <no-reply@localhost>'),
            'To: ' . $recipient->label(),
            'Subject: ' . $message->subject,
            'MIME-Version: 1.0',
        ];

        $body = $message->text;

        if ($message->html !== '') {
            $boundary = 'wispr-' . bin2hex(random_bytes(8));
            $headers[] = 'Content-Type: multipart/alternative; boundary="' . $boundary . '"';
            $body = "--{$boundary}\r\nContent-Type: text/plain; charset=utf-8\r\n\r\n" . $message->text
                . "\r\n--{$boundary}\r\nContent-Type: text/html; charset=utf-8\r\n\r\n" . $message->html
                . "\r\n--{$boundary}--\r\n";
        } else {
            $headers[] = 'Content-Type: text/plain; charset=utf-8';
        }

        $eml = implode("\r\n", $headers) . "\r\n\r\n" . str_replace("\n", "\r\n", $body);

        file_put_contents($this->directory . '/' . $id . '.eml', $eml);

        file_put_contents($this->directory . '/' . $id . '.json', (string) json_encode([
            'id' => $id,
            'date' => $date,
            'to' => $recipient->label(),
            'from' => $message->from?->label() ?? 'Wispr',
            'subject' => $message->subject,
            'text' => $message->text,
            'html' => $message->html,
            'links' => self::links($message->text),
        ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
    }

    /** @return list<string> the URLs in the text part: what a developer clicks */
    private static function links(string $text): array
    {
        preg_match_all('#https?://[^\s<>"]+#', $text, $matches);

        return array_values(array_unique($matches[0]));
    }
}
