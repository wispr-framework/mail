#!/usr/bin/env php
<?php

declare(strict_types=1);

/**
 * The mailbox viewer: Mailpit's job, without Mailpit.
 *
 *   php vendor/bin/mailbox.php                          list the messages
 *   php vendor/bin/mailbox.php --serve 8025              the same, in a browser
 *   php vendor/bin/mailbox.php --serve 8025 --host 0.0.0.0   reachable from another
 *                                                       machine on your network
 *
 * It reads the directory the Mailbox transport writes to (var/mail by default)
 * and serves it over HTTP with no dependency, no SMTP port and no second
 * process: a blocking accept loop, one request at a time, bound to localhost.
 * That is enough for a development inbox, and it cannot be exposed by accident.
 */

if (!defined('STDERR')) {
    exit(1);
}

$directory = getenv('WISPR_MAIL_DIR') ?: getcwd() . '/var/mail';
$arguments = array_slice($argv, 1);

if (!is_dir($directory)) {
    fwrite(STDERR, "No mailbox at {$directory}. Send a message first, or set WISPR_MAIL_DIR.\n");
    exit(1);
}

/** @return list<array<string, mixed>> newest first */
$read = static function (string $directory): array {
    $messages = [];

    foreach (glob($directory . '/*.json') ?: [] as $file) {
        $decoded = json_decode((string) file_get_contents($file), true);

        if (is_array($decoded)) {
            $messages[] = $decoded;
        }
    }

    usort($messages, static fn (array $a, array $b): int => strcmp((string) $b['id'], (string) $a['id']));

    return $messages;
};

if (($arguments[0] ?? '') === '--serve') {
    $port = (int) ($arguments[1] ?? 8025);
    $host = '127.0.0.1';

    foreach ($arguments as $index => $argument) {
        if ($argument === '--host' && isset($arguments[$index + 1])) {
            $host = (string) $arguments[$index + 1];
        }
    }

    $server = stream_socket_server('tcp://' . $host . ':' . $port, $errno, $error);

    if ($server === false) {
        fwrite(STDERR, "Cannot listen on {$host}:{$port}: {$error}.\n");

        if (str_contains($error, 'in use')) {
            fwrite(STDERR, "Another process already owns that port — pick another: --serve 8030\n");
        }

        exit(1);
    }

    echo "Mailbox on http://{$host}:{$port} — reading {$directory}\n";
    echo "Ctrl-C to stop.\n";

    while (true) {
        $client = @stream_socket_accept($server, -1);

        if ($client === false) {
            continue;
        }

        $request = (string) fgets($client, 2048);
        $path = '/';

        if (preg_match('#^GET\s+(\S+)#', $request, $match) === 1) {
            $path = (string) parse_url($match[1], PHP_URL_PATH);
        }

        $messages = $read($directory);
        $html = render($path, $messages, $directory);

        fwrite($client, "HTTP/1.1 200 OK\r\nContent-Type: text/html; charset=utf-8\r\n"
            . 'Content-Length: ' . strlen($html) . "\r\nConnection: close\r\n\r\n" . $html);
        fclose($client);
    }
}

$messages = $read($directory);

if ($messages === []) {
    echo "The mailbox is empty.\n";
    exit(0);
}

foreach ($messages as $message) {
    printf(
        "%s  %-28s  %s\n",
        substr((string) $message['id'], 0, 15),
        substr((string) $message['to'], 0, 28),
        (string) $message['subject'],
    );

    foreach ($message['links'] as $link) {
        echo '    ' . $link . "\n";
    }
}

exit(0);

/** @param list<array<string, mixed>> $messages */
function render(string $path, array $messages, string $directory): string
{
    $title = 'Mailbox';
    $body = '';

    if ($path !== '/' && preg_match('#^/([A-Za-z0-9-]+)$#', $path, $match) === 1) {
        foreach ($messages as $message) {
            if ($message['id'] !== $match[1]) {
                continue;
            }

            $title = (string) $message['subject'];
            $body = '<p><a href="/">&larr; all messages</a></p>'
                . '<h1>' . h((string) $message['subject']) . '</h1>'
                . '<dl><dt>To</dt><dd>' . h((string) $message['to']) . '</dd>'
                . '<dt>From</dt><dd>' . h((string) $message['from']) . '</dd>'
                . '<dt>Date</dt><dd>' . h(when($message)) . '</dd></dl>';

            foreach ($message['links'] as $link) {
                $body .= '<p class="link"><a href="' . h((string) $link) . '">' . h((string) $link) . '</a></p>';
            }

            $body .= '<pre>' . h((string) $message['text']) . '</pre>'
                . '<p class="meta">' . h((string) $message['id']) . '</p>';
            break;
        }

        if ($body === '') {
            $body = '<p><a href="/">&larr; all messages</a></p><h1>No such message</h1>';
        }

        return page($title, $body);
    }

    $body = '<meta http-equiv="refresh" content="5">'
        . '<h1>Inbox <span class="count">' . count($messages) . '</span></h1>';

    if ($messages === []) {
        $body .= '<p class="meta">Empty.</p>';
    }

    foreach ($messages as $message) {
        $body .= '<a class="item" href="/' . h((string) $message['id']) . '">'
            . '<span class="subject">' . h((string) $message['subject']) . '</span>'
            . '<span class="to">' . h((string) $message['to']) . '</span>'
            . '<span class="date">' . h(when($message)) . '</span></a>';
    }

    return page($title, $body);
}

/**
 * The date a person can read.
 *
 * The `date` header is RFC 2822; it is converted to the machine's timezone
 * because the message was written in UTC and a developer wants their own clock.
 */
function when(array $message): string
{
    $raw = (string) ($message['date'] ?? '');
    $parsed = DateTimeImmutable::createFromFormat(DATE_RFC2822, $raw);

    if ($parsed === false) {
        return $raw;
    }

    return $parsed->setTimezone(new DateTimeZone(date_default_timezone_get()))->format('d/m H:i');
}

function h(string $text): string
{
    return htmlspecialchars($text, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function page(string $title, string $body): string
{
    return '<!doctype html><html lang="en"><head><meta charset="utf-8">'
        . '<meta name="viewport" content="width=device-width, initial-scale=1">'
        . '<title>' . h($title) . '</title><style>'
        . ':root{--ink:#1a1f2b;--muted:#5c6577;--line:#e3e7ee;--accent:#2f6feb}'
        . '*{box-sizing:border-box}body{margin:0;padding:2rem 1.25rem;background:#fbfcfe;color:var(--ink);'
        . 'font:15px/1.6 ui-sans-serif,system-ui,-apple-system,"Segoe UI",Roboto,sans-serif}'
        . 'main{max-width:44rem;margin:0 auto}h1{font-size:1.4rem;margin:0 0 1.25rem;letter-spacing:-.02em}'
        . '.count{font-size:.8rem;color:var(--muted);font-weight:400;margin-left:.4rem}'
        . 'a{color:var(--accent);text-decoration:none}.item{display:grid;gap:.1rem;padding:.7rem 0;'
        . 'border-bottom:1px solid var(--line);color:var(--ink)}.item:hover{background:#f3f6fc}'
        . '.subject{font-weight:620}.to{font-size:.82rem;color:var(--muted)}'
        . '.date{font-size:.75rem;color:var(--muted);font-variant-numeric:tabular-nums}'
        . 'pre{white-space:pre-wrap;background:#fff;border:1px solid var(--line);border-radius:.5rem;'
        . 'padding:1rem;overflow:auto}dl{display:grid;grid-template-columns:4rem 1fr;gap:.2rem 1rem;'
        . 'font-size:.88rem;margin:0 0 1.25rem}dt{color:var(--muted)}dd{margin:0;word-break:break-all}'
        . '.link{background:#eef4ff;border-radius:.4rem;padding:.5rem .7rem;word-break:break-all}'
        . '.meta{color:var(--muted);font-size:.78rem;font-family:ui-monospace,monospace}'
        . '</style></head><body><main>' . $body . '</main></body></html>';
}
