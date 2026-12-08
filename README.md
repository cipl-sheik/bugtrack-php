# BugTrack PHP package

Reports uncaught exceptions, fatal errors, and warnings from **plain PHP** (no Laravel) to the Go BugTrack API (`POST /api/v1/ingest`).

Use [`ciplnew/bugtracking`](https://github.com/cipl-sheik/bugtrack-laravel) for Laravel. This package does not depend on `illuminate/support` and will not boot inside a framework for you.

## Requirements

- PHP 8.1+
- `ext-curl` and `ext-json`
- A BugTrack / AppRadar project API key

## Install

Packagist has no tagged release yet. Require `dev-main` from GitHub:

```bash
composer config repositories.bugtrack-php vcs https://github.com/cipl-sheik/bugtrack-php.git
composer require ciplnew/bugtracking-php:dev-main
```

Call `init()` once from a file that **every** page already includes (a shared `config.php` / `bootstrap.php`). Scripts that never load that file are not reported. A parse error in the entry file **before** `vendor/autoload.php` cannot be seen.

```php
require __DIR__ . '/vendor/autoload.php';

\Ciplnew\BugTrackingPhp\BugTrack::init([
    'url' => getenv('BUGTRACK_URL'),
    'key' => getenv('BUGTRACK_KEY'),
    'environment' => getenv('BUGTRACK_ENVIRONMENT') ?: 'production',
    // Optional. Defaults to getcwd(). Paths in stack traces are relative to this directory.
    'project_root' => __DIR__,
]);
```

`init()` reads the same variables when you omit the array:

```env
BUGTRACK_ENABLED=true
BUGTRACK_URL=http://127.0.0.1:8080/api/v1/ingest
BUGTRACK_KEY=YOUR_PROJECT_KEY
BUGTRACK_ENVIRONMENT=production
```

Or a DSN (`BUGTRACK_DSN=http://YOUR_PROJECT_KEY@127.0.0.1:8080/1`). `BUG_TRCAK_KEY` is still read if `BUGTRACK_KEY` is empty.

The client sends `X-BugTrack-Key`. Timeouts default to 2s connect and 3s total (`BUGTRACK_CONNECT_TIMEOUT_MS`, `BUGTRACK_TIMEOUT_MS`). If the API is down or slow, the original PHP error is unchanged. Set `BUGTRACK_TRACE=1` to print the HTTP status and response body on stderr (the API key is not printed). `BugTrack::lastHttpStatus()` is that same status, or `0` when nothing was sent.

## What is sent

JSON for the Go ingest contract:

- `exception.type` / `exception.message` / `exception.file` / `exception.line`
- `stacktrace` frames with `pre_context`, `context_line`, and `post_context`
- `platform=php`, `sdk.name=bugtrack-php`
- request method and URL path (query string, `$_POST`, cookies, and raw `$_SERVER` are not sent)
- `runtime` PHP and OS versions, with no Laravel version

Captured automatically after `init()`:

- Uncaught exceptions (`set_exception_handler`, chaining a handler you already registered)
- Fatal errors PHP only reports at shutdown (`E_ERROR`, `E_PARSE`, `E_CORE_ERROR`, `E_COMPILE_ERROR`), if `init()` already ran
- Warnings and recoverable errors (`E_WARNING`, `E_USER_WARNING`, `E_RECOVERABLE_ERROR`, `E_USER_ERROR`)

Notices and deprecations are skipped so a legacy app does not open an issue for every `E_NOTICE`. Pass `error_types` to `init()` to change the bitmask.

Inside an existing `try/catch`:

```php
try {
    risky();
} catch (\Throwable $e) {
    \Ciplnew\BugTrackingPhp\BugTrack::captureException($e);
    throw $e;
}
```

There is no logged-in user helper. Set one yourself when you know who is signed in:

```php
\Ciplnew\BugTrackingPhp\BugTrack::setUser([
    'id' => $userId,
    'email' => $email,
]);
```

CLI scripts (`php cron.php`) report exceptions and omit HTTP request context.

## What this package does not do

- It does not hook WordPress, CodeIgniter, Symfony, or Laravel. Laravel apps should keep `ciplnew/bugtracking`.
- It does not discover entry scripts. Each public PHP file must load the shared include, or those requests stay invisible.
