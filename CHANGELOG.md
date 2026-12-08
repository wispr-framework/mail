# Changelog

## 0.1.0-alpha — 2026-12-08

First published pre-release. No backwards-compatibility promise yet.

- **Message and Address** — immutable value objects. `to()`, `from()`,
  `subject()`, `text()`, `html()` each return a new message. An address, a
  display name or a subject containing CR, LF, NUL, `,`, `;`, `<`, `>` or `"` is
  refused with `E_MAIL_RECIPIENT`: a header is written by concatenation, so those
  characters forge one.
- **Mailer** — the port: `send(Message $message): void`, and nothing else. An
  application type-hints this interface, never a transport.
- **Transport\Log** — one line per message with the address, the subject and the
  **length** of each body part, never the body. Creates its directory; a sink it
  cannot write falls back to `error_log()` instead of failing the request.
- **Transport\Symfony** — `symfony/mailer` built from a DSN
  (`smtp://`, `smtps://`, `null://`), optional default sender. Constructed only
  after `class_exists()` succeeds on the library's three public names, so `Log`
  works in a checkout with no `composer install`. Library and DSN failures become
  `E_MAIL_TRANSPORT` with a fix.
- **MailerFactory** — `log(string $path)` and `smtp(string $dsn, ?string $from)`.
- 36 checks in the package, no network access.

Known gaps: no attachments, no templates, no queue, no retries or bounce
handling. `Mailer::log()` from the first sketch became `MailerFactory::log()`: a
static factory on the interface would force every transport to implement both.
