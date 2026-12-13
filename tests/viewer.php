<?php

declare(strict_types=1);

/**
 * The development mailbox: what it shows, what it remembers, what it deletes.
 *
 * The viewer is a tool, not the framework — and an unreliable tool wastes more
 * time than no tool. These tests run the real server against a throwaway
 * mailbox, because the bugs that mattered (a date that was not a date, a folder
 * field shown as a recipient) only appear once it renders.
 *
 * Run: php8.6 packages/mail/tests/viewer.php
 */

$passed = 0;
$failed = 0;

function check(string $label, bool $ok, string $detail = ''): void
{
    global $passed, $failed;

    if ($ok) {
        $passed++;
        printf("  \033[32mok\033[0m   %s\n", $label);

        return;
    }

    $failed++;
    printf("  \033[31mFAIL\033[0m %s%s\n", $label, $detail === '' ? '' : " — {$detail}");
}

function fetch(string $url): array
{
    $context = stream_context_create(['http' => [
        'method' => 'GET',
        'follow_location' => 0,
        'ignore_errors' => true,
        'timeout' => 10,
    ]]);

    $body = (string) @file_get_contents($url, false, $context);
    $status = 0;

    foreach ($http_response_header ?? [] as $line) {
        if (preg_match('~^HTTP/\S+\s+(\d{3})~', $line, $m) === 1) {
            $status = (int) $m[1];
        }
    }

    return ['status' => $status, 'body' => $body];
}

/** A message as the transport writes it. */
function message(string $id, string $subject, string $from, string $to, string $date): void
{
    global $directory;

    file_put_contents($directory . '/' . $id . '.json', (string) json_encode([
        'id' => $id,
        'subject' => $subject,
        'from' => $from,
        'to' => $to,
        'date' => $date,
        'text' => "Hello,\n\nBody of {$subject}.\n",
        'links' => [],
    ]));
}

/* ------------------------------------------------------------------ setup -- */

$root = sys_get_temp_dir() . '/mailbox-test-' . bin2hex(random_bytes(4));
$directory = $root . '/var/mail';
mkdir($directory, 0o775, true);

$rfc = (new DateTimeImmutable('2026-12-11 08:36:38', new DateTimeZone('UTC')))->format(DATE_RFC2822);

message('20261211-083638-aaaaaa', 'A cast-iron pan', 'Marie <marie@example.test>', 'Alice <alice@example.test>', $rfc);
message('20261211-091500-bbbbbb', 'Old message, bare stamp', 'Bob <bob@example.test>', 'Alice <alice@example.test>', '091500-0');

/* one of them has been opened already */
file_put_contents($directory . '/20261211-083638-aaaaaa.read', (string) time());

$port = 8900 + random_int(0, 200);
$base = 'http://127.0.0.1:' . $port;

$server = proc_open(
    [PHP_BINARY, __DIR__ . '/../bin/mailbox.php', '--serve', (string) $port],
    [1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']],
    $pipes,
    $root,
    ['PATH' => getenv('PATH') ?: '', 'TZ' => 'Europe/Paris'],
);

if (!is_resource($server)) {
    fwrite(STDERR, "cannot start the mailbox viewer\n");
    exit(1);
}

register_shutdown_function(static function () use ($server): void {
    proc_terminate($server);
});

for ($i = 0; $i < 50; $i++) {
    $probe = @fsockopen('127.0.0.1', $port, $errno, $errstr, 0.1);

    if (is_resource($probe)) {
        fclose($probe);

        break;
    }

    usleep(100_000);
}

echo "\nMailbox viewer — {$base}\n\n";

/* ------------------------------------------------------------------- list -- */

$list = fetch($base . '/')['body'];

check('the list renders', str_contains($list, 'Inbox'), substr($list, 0, 80));
check('it shows the sender', str_contains($list, 'From Marie &lt;marie@example.test&gt;') || str_contains($list, 'From Marie <marie@example.test>'));
check('it shows the recipient', str_contains($list, 'To Alice') || str_contains($list, 'To &lt;alice@example.test&gt;') || str_contains($list, 'alice@example.test'));

/* the timezone is explicit: this is the bug that made a date unreadable */
check('the date carries its timezone', preg_match('~\d{1,2} \w{3}, \d{2}:\d{2} \w{2,4}~', $list) === 1, 'no zone found');

/* the legacy message has no parseable Date header: the id carries it */
check('a legacy bare stamp is read from the id', str_contains($list, 'unknown date') === false, 'date shown as garbage');

/* read state */
check('an opened message is not bold', str_contains($list, 'font-weight:400') && substr_count($list, 'font-weight:400') >= 2);
check('an unread message is bold', str_contains($list, 'font-weight:700'));
check('the unread count is shown', str_contains($list, '1 unread'));

/* ----------------------------------------------------------------- detail -- */

$detail = fetch($base . '/20261211-091500-bbbbbb');
check('the detail renders', $detail['status'] === 200 && str_contains($detail['body'], 'Old message, bare stamp'));
check('the detail shows From, To and Date', str_contains($detail['body'], 'From') && str_contains($detail['body'], 'To') && str_contains($detail['body'], 'Date'));
check('opening a message marks it read', is_file($directory . '/20261211-091500-bbbbbb.read'));

$relist = fetch($base . '/')['body'];
check('the count drops after reading', str_contains($relist, '1 unread') === false, 'still 1 unread');

/* ----------------------------------------------------------------- delete -- */

$deleted = fetch($base . '/delete?id=20261211-083638-aaaaaa');
check('delete answers 303', $deleted['status'] === 303, (string) $deleted['status']);
check('the message file is gone', !is_file($directory . '/20261211-083638-aaaaaa.json'));
check('its read marker is gone', !is_file($directory . '/20261211-083638-aaaaaa.read'));
check('the other message survives', is_file($directory . '/20261211-091500-bbbbbb.json'));

$after = fetch($base . '/')['body'];
check('the deleted message leaves the list', str_contains($after, 'A cast-iron pan') === false);

/* a path that is not an id deletes nothing */
fetch($base . '/delete?id=' . urlencode('../etc/passwd'));
check('a traversal attempt deletes nothing', is_file($directory . '/20261211-091500-bbbbbb.json'));

/* ------------------------------------------------------------ emptier la boîte -- */

// Emptying asks on a page, not in a javascript: popup — and the question itself must not
// delete anything, or a click one pixel off takes the whole mailbox.
$ask = fetch($base . '/delete-all');
check('delete-all asks first', $ask['status'] === 200 && str_contains($ask['body'], 'Delete everything'), (string) $ask['status']);
check('and the question deletes nothing', is_file($directory . '/20261211-091500-bbbbbb.json'));
check('no popup is asked for', str_contains($ask['body'], 'confirm(') === false);

$emptied = fetch($base . '/delete-all?yes=1');
check('the second click answers 303', $emptied['status'] === 303, (string) $emptied['status']);
check('and the mailbox is empty', (glob($directory . '/*.json') ?: []) === []);

printf("\n%d passed, %d failed\n", $passed, $failed);

/* ----------------------------------------------------------------- cleanup -- */

foreach (glob($directory . '/*') ?: [] as $file) {
    @unlink($file);
}

@rmdir($directory);
@rmdir($root . '/var');
@rmdir($root);

exit($failed === 0 ? 0 : 1);
