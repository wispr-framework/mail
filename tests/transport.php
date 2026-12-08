<?php

declare(strict_types=1);

/**
 * The transport contract: the log transport writes a line and never throws on a
 * bad sink; the Symfony transport refuses an unusable DSN or a missing library
 * with E_MAIL_TRANSPORT. No network, ever.
 *
 * Run: php8.6 packages/mail/tests/transport.php
 */

use Wispr\Mail\MailException;
use Wispr\Mail\Mailer;
use Wispr\Mail\MailerFactory;
use Wispr\Mail\Message;

require __DIR__ . '/bootstrap.php';

$h = new Harness();

$root = sys_get_temp_dir() . '/wispr-mail-' . bin2hex(random_bytes(6));
$logPath = $root . '/storage/logs/mail.log';

$message = static fn (string $subject, string $text): Message => (new Message())
    ->to('ada@example.com', 'Ada Lovelace')
    ->from('bookings@example.com', 'Bookings')
    ->subject($subject)
    ->text($text);

echo "log transport\n";
$log = MailerFactory::log($logPath);
$h->ok('the factory returns a Mailer', $log instanceof Mailer);
$h->ok('the log transport is not the Symfony one', !($log instanceof \Wispr\Mail\Transport\Symfony));

$log->send($message('Your booking', 'Two seats on 10 December.'));
$h->ok('it creates the directory it was pointed at', is_file($logPath));

$lines = explode("\n", trim((string) file_get_contents($logPath)));
$h->ok('one line per message', count($lines) === 1);
$h->ok('the line names the recipient', str_contains($lines[0], 'ada@example.com'));
$h->ok('the line names the subject', str_contains($lines[0], 'Your booking'));
$h->ok('the line names the sender', str_contains($lines[0], 'bookings@example.com'));
$h->ok('the line carries the body length', str_contains($lines[0], 'text=25'));

$log->send($message('Second', 'Another one.'));
$lines = explode("\n", trim((string) file_get_contents($logPath)));
$h->ok('a second message appends a second line', count($lines) === 2);

echo "\nlong bodies stay out of the log\n";
$body = str_repeat('reset-token-0123456789 ', 80);
$log->send($message('Password reset', $body));
$raw = (string) file_get_contents($logPath);
$last = explode("\n", trim($raw))[2] ?? '';
$h->ok('a long body is written as its length', str_contains($last, 'text=' . strlen($body)));
$h->ok('the body itself is never written', !str_contains($raw, 'reset-token'));

echo "\nthe sink never fails the request\n";
$blocked = $root . '/blocked';
file_put_contents($blocked, 'a file, not a directory');
$errorLog = $root . '/php-error.log';
$previousErrorLog = ini_set('error_log', $errorLog);

$fallback = MailerFactory::log($blocked . '/mail.log');
$threw = false;

try {
    $fallback->send($message('Fallback subject', 'body'));
} catch (\Throwable) {
    $threw = true;
}

$h->ok('a directory that cannot be created does not stop the send', !$threw);
$h->ok(
    'the line goes to the error log instead',
    str_contains((string) @file_get_contents($errorLog), 'Fallback subject'),
);
ini_set('error_log', $previousErrorLog === false ? '' : $previousErrorLog);

echo "\nrecipient rule holds for every transport\n";
try {
    $log->send(new Message());
    $h->ok('an unaddressed message is refused by the transport', false);
} catch (MailException $e) {
    $h->ok(
        'an unaddressed message is E_MAIL_RECIPIENT',
        $e->errorCode === MailException::RECIPIENT,
    );
}

echo "\nsymfony transport\n";
$symfonyPresent = class_exists('Symfony\\Component\\Mailer\\Mailer');
$h->ok('Transport\\Symfony::available() agrees with class_exists', \Wispr\Mail\Transport\Symfony::available() === $symfonyPresent);

$code = null;
$fix = '';

try {
    MailerFactory::smtp('not a dsn');
} catch (MailException $e) {
    $code = $e->errorCode;
    $fix = $e->fix;
}

$h->ok(
    'an unusable DSN, or an absent library, is E_MAIL_TRANSPORT',
    $code === MailException::TRANSPORT,
);
$h->ok('the refusal carries a fix', $fix !== '');

if (!$symfonyPresent) {
    echo "  note  symfony/mailer is absent: the null:// round trip is skipped\n";
} else {
    $null = MailerFactory::smtp('null://null', 'bookings@example.com');
    $sent = true;

    try {
        $null->send($message('Null transport', 'Discarded.'));
    } catch (\Throwable $e) {
        $sent = false;
        echo '        ' . $e->getMessage() . "\n";
    }

    $h->ok('null://null accepts a message without touching the network', $sent);

    try {
        $null->send(new Message());
        $h->ok('the null transport still refuses an unaddressed message', false);
    } catch (MailException $e) {
        $h->ok(
            'the null transport refuses an unaddressed message with E_MAIL_RECIPIENT',
            $e->errorCode === MailException::RECIPIENT,
        );
    }

    try {
        MailerFactory::smtp('null://null')->send($message('No sender', 'body'));
        $h->ok('a message with no sender is reported, not silently dropped', false);
    } catch (MailException $e) {
        $h->ok(
            'a message with no sender is E_MAIL_TRANSPORT',
            $e->errorCode === MailException::TRANSPORT,
        );
    }
}

// Temporary tree, nothing left behind.
if (is_dir($root) && !is_dir($blocked)) {
    @unlink($blocked);
}

$iterator = is_dir($root)
    ? new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS),
        RecursiveIteratorIterator::CHILD_FIRST,
    )
    : null;

foreach ($iterator ?? [] as $entry) {
    $entry->isDir() ? @rmdir($entry->getPathname()) : @unlink($entry->getPathname());
}

@rmdir($root);

exit($h->report());
