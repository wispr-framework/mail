<?php

declare(strict_types=1);

/**
 * The message contract: an immutable value, and the address rules that keep a
 * header from being forged.
 *
 * Run: php8.6 packages/mail/tests/message.php
 */

use Wispr\Mail\MailException;
use Wispr\Mail\Message;

require __DIR__ . '/bootstrap.php';

$h = new Harness();

echo "message\n";
$message = (new Message())
    ->to('ada@example.com', 'Ada Lovelace')
    ->from('bookings@example.com', 'Bookings')
    ->subject('Your booking')
    ->text('Two seats on 10 December.')
    ->html('<p>Two seats on 10 December.</p>');

$h->ok('the recipient is kept', $message->to?->email === 'ada@example.com');
$h->ok('the recipient name is kept', $message->to?->name === 'Ada Lovelace');
$h->ok('the sender is kept', $message->from?->email === 'bookings@example.com');
$h->ok('the subject is kept', $message->subject === 'Your booking');
$h->ok('the text part is kept', $message->text === 'Two seats on 10 December.');
$h->ok('the html part is kept', $message->html === '<p>Two seats on 10 December.</p>');
$h->ok(
    'an address reads as name <email>',
    $message->to?->label() === 'Ada Lovelace <ada@example.com>',
);
$h->ok(
    'a bare address has no label decoration',
    (new Message())->to('ada@example.com')->to?->label() === 'ada@example.com',
);
$h->ok(
    'bodyLength counts both parts',
    $message->bodyLength() === strlen($message->text) + strlen($message->html),
);

echo "\nimmutability\n";
$renamed = $message->subject('Your booking, updated');
$h->ok('a setter returns a new message', $renamed !== $message);
$h->ok('the original subject is unchanged', $message->subject === 'Your booking');
$h->ok('the new message carries the change', $renamed->subject === 'Your booking, updated');
$h->ok('the other fields are carried over', $renamed->to?->email === 'ada@example.com');

echo "\nrecipient rules\n";
try {
    (new Message())->recipient();
    $h->ok('a message without a recipient is refused', false);
} catch (MailException $e) {
    $h->ok(
        'a message without a recipient is refused with E_MAIL_RECIPIENT',
        $e->errorCode === MailException::RECIPIENT && $e->errorCode === 'E_MAIL_RECIPIENT',
    );
    $h->ok('the refusal carries a fix', $e->fix !== '');
}

$h->ok(
    'the code names are stable',
    MailException::TRANSPORT === 'E_MAIL_TRANSPORT' && MailException::RECIPIENT === 'E_MAIL_RECIPIENT',
);

try {
    (new Message())->to("ada@example.com\r\nBcc: eve@example.com");
    $h->ok('a header-injecting address is refused', false);
} catch (MailException $e) {
    $h->ok(
        'a header-injecting address is E_MAIL_RECIPIENT',
        $e->errorCode === MailException::RECIPIENT,
    );
}

try {
    (new Message())->to('not-an-address');
    $h->ok('an address without a domain is refused', false);
} catch (MailException $e) {
    $h->ok('an address without a domain is E_MAIL_RECIPIENT', $e->errorCode === MailException::RECIPIENT);
}

try {
    (new Message())->to('ada@example.com')->subject("Hi\r\nBcc: eve@example.com");
    $h->ok('a line break in the subject is refused', false);
} catch (MailException $e) {
    $h->ok('a line break in the subject is E_MAIL_RECIPIENT', $e->errorCode === MailException::RECIPIENT);
}

exit($h->report());
