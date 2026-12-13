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

    // Only the launcher speaks. Under `php -S` this same file runs as the router
    // for every request, and a banner there becomes response body — which is why
    // no header could be sent afterwards.
    if (PHP_SAPI !== 'cli-server') {
        echo "Mailbox on http://{$host}:{$port} — reading {$directory}\n";
        echo "Ctrl-C to stop.\n";
    }

    while (true) {
        $client = @stream_socket_accept($server, -1);

        if ($client === false) {
            continue;
        }

        $request = (string) fgets($client, 2048);
        $path = '/';

        $target = '/';

        if (preg_match('#^GET\s+(\S+)#', $request, $match) === 1) {
            $target = (string) $match[1];
        }

        $path = (string) parse_url($target, PHP_URL_PATH);
        $query = [];
        parse_str((string) parse_url($target, PHP_URL_QUERY), $query);

        // This server writes the response by hand, so a redirect is a written
        // status line — header() would only warn, after the banner already went out.
        if ($path === '/delete-all' && ($query['yes'] ?? '') === '1') {
            foreach (glob($directory . '/*.{json,eml,read}', GLOB_BRACE) ?: [] as $file) {
                @unlink($file);
            }

            fwrite($client, "HTTP/1.1 303 See Other\r\nLocation: /\r\nContent-Length: 0\r\nConnection: close\r\n\r\n");
            fclose($client);

            continue;
        }

        // Exactly /delete: a prefix match swallowed /delete-all and redirected it to the
        // list, so the confirmation page never appeared.
        if ($path === '/delete') {
            $id = (string) ($query['id'] ?? '');

            if (preg_match('#^[A-Za-z0-9-]+$#', $id) === 1) {
                foreach (['.json', '.eml', '.read'] as $suffix) {
                    @unlink($directory . '/' . $id . $suffix);
                }
            }

            fwrite($client, "HTTP/1.1 303 See Other\r\nLocation: /\r\nContent-Length: 0\r\nConnection: close\r\n\r\n");
            fclose($client);

            continue;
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

    // Emptying the mailbox asks on a page, not in a window: a click one pixel off should
    // never delete a hundred messages, and a javascript: confirm is a popup to dismiss.
    if ($path === '/delete-all') {
        $count = count($messages);

        return page('Empty the mailbox', '<h1>Delete all ' . $count . ' message' . ($count === 1 ? '' : 's') . '?</h1>'
            . '<p>Every message in the mailbox goes, and nothing keeps a copy.</p>'
            . '<p style="margin-top:1.5rem"><a href="/delete-all?yes=1" style="color:#c0392b;font-weight:700">'
            . 'Delete everything</a> &nbsp;&middot;&nbsp; <a href="/">Keep them</a></p>');
    }

    if ($path !== '/' && preg_match('#^/([A-Za-z0-9-]+)$#', $path, $match) === 1) {
        foreach ($messages as $message) {
            if ($message['id'] !== $match[1]) {
                continue;
            }

            $title = (string) $message['subject'];
            markRead($directory, (string) $message['id']);

            $body = '<p><a href="/">&larr; all messages</a> &nbsp; '
                . '<a href="/delete?id=' . h((string) $message['id']) . '" style="color:#c0392b">Delete</a></p>'
                . '<h1>' . h((string) $message['subject']) . '</h1>'
                . '<dl><dt>From</dt><dd>' . h((string) $message['from']) . '</dd>'
                . '<dt>To</dt><dd>' . h((string) $message['to']) . '</dd>'
                . '<dt>Date</dt><dd>' . h(when($message, true)) . '</dd></dl>';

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

    $unread = 0;

    foreach ($messages as $message) {
        if (!isRead($directory, (string) $message['id'])) {
            $unread++;
        }
    }

    $body = '<meta http-equiv="refresh" content="5">'
        . '<h1>Inbox <span class="count">' . count($messages) . '</span>'
        . ($unread > 0 ? ' <span class="unread">' . $unread . ' unread</span>' : '')
        . ($messages === [] ? '' : ' <a class="count" href="/delete-all" style="color:#c0392b">delete all</a>')
        . '</h1>';

    if ($messages === []) {
        $body .= '<p class="meta">Empty.</p>';
    }

    foreach ($messages as $message) {
        $read = isRead($directory, (string) $message['id']);
        $weight = $read ? '400' : '700';

        $body .= '<div style="display:flex;gap:12px;align-items:baseline;'
            . 'padding:8px 0;border-bottom:1px solid #eee">'
            . '<a href="/' . h((string) $message['id']) . '" style="flex:1;text-decoration:none;color:inherit">'
            . '<span style="font-weight:' . $weight . '">' . h((string) $message['subject']) . '</span>'
            . '<span style="display:block;font-size:12px;color:#666;font-weight:400">'
            . 'From ' . h((string) $message['from']) . ' &middot; To ' . h((string) $message['to'])
            . '</span></a>'
            . '<span style="font-size:12px;color:#666;white-space:nowrap;font-weight:400">'
            . h(when($message)) . '</span>'
            . '<a href="/delete?id=' . h((string) $message['id']) . '" '
            . 'style="font-size:12px;color:#c0392b;text-decoration:none;font-weight:400">Delete</a></div>';
    }

    return page($title, $body);
}

/**
 * The date a person can read.
 *
 * The `date` header is RFC 2822; it is converted to the machine's timezone
 * because the message was written in UTC and a developer wants their own clock.
 */
function when(array $message, bool $long = false): string
{
    $zone = new DateTimeZone(date_default_timezone_get());
    $raw = (string) ($message['date'] ?? '');
    $parsed = $raw === '' ? false : DateTimeImmutable::createFromFormat(DATE_RFC2822, $raw);

    // Older messages were written with a bare `His-random` stamp. The date is
    // still in the id, so it is read from there rather than shown as gibberish.
    if ($parsed === false && preg_match('~^(\d{4})(\d{2})(\d{2})-(\d{2})(\d{2})(\d{2})~', (string) ($message['id'] ?? ''), $m) === 1) {
        $parsed = new DateTimeImmutable(
            sprintf('%s-%s-%s %s:%s:%s', $m[1], $m[2], $m[3], $m[4], $m[5], $m[6]),
            new DateTimeZone('UTC'),
        );
    }

    if ($parsed === false) {
        return $raw === '' ? 'unknown date' : $raw;
    }

    $local = $parsed->setTimezone($zone);

    return $long
        ? $local->format('D j M Y, H:i:s T')
        : $local->format('j M, H:i T');
}

function readMarker(string $directory, string $id): string
{
    return $directory . '/' . $id . '.read';
}

function isRead(string $directory, string $id): bool
{
    return is_file(readMarker($directory, $id));
}

function markRead(string $directory, string $id): void
{
    if (preg_match('~^[A-Za-z0-9-]+$~', $id) === 1 && !is_file(readMarker($directory, $id))) {
        @file_put_contents(readMarker($directory, $id), (string) time());
    }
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
