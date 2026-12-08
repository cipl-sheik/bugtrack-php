<?php

declare(strict_types=1);

namespace Ciplnew\BugTrackingPhp;

use Error;
use ErrorException;
use Throwable;
use WeakMap;

/**
 * Reports plain PHP exceptions and selected errors to POST /api/v1/ingest.
 *
 * Call BugTrack::init() once from a file that every entry script loads.
 * Reporting is fire-and-forget: a down API does not change the original error.
 */
class BugTrack
{
    public const VERSION = '1.0.0';

    private const MAX_FRAMES = 30;

    private const CONTEXT_LINES = 5;

    private const MAX_MESSAGE = 2000;

    /** @var array<string, mixed> */
    private static array $config = [];

    private static bool $configured = false;

    private static bool $handlersRegistered = false;

    private static bool $sending = false;

    private static bool $exceptionHandled = false;

    /** @var WeakMap<Throwable, true>|null */
    private static ?WeakMap $reported = null;

    /** @var array<string, true> */
    private static array $reportedFatals = [];

    /** @var array{id?: string, email?: string}|null */
    private static ?array $user = null;

    /** @var callable|null */
    private static $previousExceptionHandler;

    /** @var callable|null */
    private static $previousErrorHandler;

    private static int $lastHttpStatus = 0;

    public static function lastHttpStatus(): int
    {
        return self::$lastHttpStatus;
    }

    /**
     * @param array{
     *     enabled?: bool|string|int,
     *     dsn?: string,
     *     url?: string,
     *     key?: string,
     *     environment?: string,
     *     project_root?: string,
     *     error_types?: int,
     *     connect_timeout_ms?: int,
     *     timeout_ms?: int
     * } $options
     */
    public static function init(array $options = []): void
    {
        self::ensureConfig($options);

        if (self::$handlersRegistered) {
            return;
        }

        self::$handlersRegistered = true;
        self::$previousExceptionHandler = set_exception_handler([self::class, 'handleException']);
        self::$previousErrorHandler = set_error_handler(
            [self::class, 'handleError'],
            self::errorTypes()
        );
        register_shutdown_function([self::class, 'handleShutdown']);
    }

    /**
     * @param array{id?: string|int, email?: string}|null $user
     */
    public static function setUser(?array $user): void
    {
        if ($user === null) {
            self::$user = null;

            return;
        }

        self::$user = array_filter([
            'id' => isset($user['id']) ? (string) $user['id'] : null,
            'email' => isset($user['email']) ? (string) $user['email'] : null,
        ], static function ($value) {
            return $value !== null && $value !== '';
        });
    }

    public static function captureException(Throwable $e): void
    {
        self::ensureConfig();
        self::report($e);
    }

    public static function handleException(Throwable $e): void
    {
        if (self::$exceptionHandled) {
            return;
        }

        self::$exceptionHandled = true;
        self::report($e);

        $previous = self::$previousExceptionHandler;
        if (is_callable($previous)) {
            $previous($e);

            return;
        }

        restore_exception_handler();
        throw $e;
    }

    public static function handleError(int $severity, string $message, string $file = '', int $line = 0): bool
    {
        if ((error_reporting() & $severity) === 0) {
            return false;
        }

        if (($severity & self::errorTypes()) === 0) {
            return false;
        }

        self::report(new ErrorException($message, 0, $severity, $file, $line));

        $previous = self::$previousErrorHandler;
        if (is_callable($previous)) {
            return $previous($severity, $message, $file, $line) === true;
        }

        return false;
    }

    public static function handleShutdown(): void
    {
        $last = error_get_last();
        if (! is_array($last)) {
            return;
        }

        $message = (string) ($last['message'] ?? '');
        if (self::$exceptionHandled && str_starts_with($message, 'Uncaught ')) {
            return;
        }

        $type = (int) ($last['type'] ?? 0);
        if (! self::isFatalSeverity($type)) {
            return;
        }

        self::report(new ErrorException(
            $message,
            0,
            $type,
            (string) ($last['file'] ?? ''),
            (int) ($last['line'] ?? 0)
        ));
    }

    /**
     * @param array<string, mixed> $options
     */
    private static function ensureConfig(array $options = []): void
    {
        if (self::$configured && $options === []) {
            return;
        }

        $key = self::envString('BUGTRACK_KEY');
        if ($key === '') {
            $key = self::envString('BUG_TRCAK_KEY');
        }

        $environment = self::envString('BUGTRACK_ENVIRONMENT');

        self::$config = array_merge([
            'enabled' => self::envBool('BUGTRACK_ENABLED', true),
            'dsn' => self::envString('BUGTRACK_DSN'),
            'url' => self::envString('BUGTRACK_URL'),
            'key' => $key,
            'environment' => $environment !== '' ? $environment : 'production',
            'project_root' => getcwd() ?: '',
            'error_types' => E_WARNING | E_USER_WARNING | E_RECOVERABLE_ERROR | E_USER_ERROR,
            'connect_timeout_ms' => self::envInt('BUGTRACK_CONNECT_TIMEOUT_MS', 2000),
            'timeout_ms' => self::envInt('BUGTRACK_TIMEOUT_MS', 3000),
        ], $options);

        self::$configured = true;
    }

    private static function report(Throwable $e): void
    {
        self::$lastHttpStatus = 0;

        if (self::$sending || ! self::shouldSend()) {
            return;
        }

        $fatalKey = $e->getFile().':'.$e->getLine().':'.$e->getMessage();
        if ($e instanceof ErrorException && self::isFatalSeverity($e->getSeverity())) {
            if (isset(self::$reportedFatals[$fatalKey])) {
                return;
            }
            self::$reportedFatals[$fatalKey] = true;
        }

        self::$reported ??= new WeakMap();
        if (isset(self::$reported[$e])) {
            return;
        }
        self::$reported[$e] = true;

        [$url, $key] = self::endpoint();
        self::$sending = true;
        try {
            self::send($url, $key, self::payload($e));
        } catch (Throwable $ignored) {
            // Reporting must never replace the original failure.
        } finally {
            self::$sending = false;
        }
    }

    private static function shouldSend(): bool
    {
        if (! self::isEnabled()) {
            return false;
        }

        [$url, $key] = self::endpoint();

        return $url !== '' && $key !== '';
    }

    private static function isEnabled(): bool
    {
        $value = self::$config['enabled'] ?? true;
        if (is_bool($value)) {
            return $value;
        }
        if (is_int($value)) {
            return $value !== 0;
        }

        return ! in_array(strtolower(trim((string) $value)), ['0', 'false', 'off', 'no', ''], true);
    }

    private static function errorTypes(): int
    {
        return (int) (self::$config['error_types'] ?? (E_WARNING | E_USER_WARNING | E_RECOVERABLE_ERROR | E_USER_ERROR));
    }

    /**
     * @return array{0: string, 1: string}
     */
    private static function endpoint(): array
    {
        $dsn = trim((string) (self::$config['dsn'] ?? ''));
        $url = rtrim(trim((string) (self::$config['url'] ?? '')), '/');
        $key = trim((string) (self::$config['key'] ?? ''));

        if ($dsn !== '') {
            $parts = parse_url($dsn);
            if (is_array($parts) && ! empty($parts['user'])) {
                $key = (string) $parts['user'];
            }
            if ($url === '' && is_array($parts) && ! empty($parts['host'])) {
                $scheme = $parts['scheme'] ?? 'http';
                $port = isset($parts['port']) ? ':'.$parts['port'] : '';
                $url = $scheme.'://'.$parts['host'].$port.'/api/v1/ingest';
            }
        }

        if ($url === '') {
            $url = 'http://127.0.0.1:8080/api/v1/ingest';
        } elseif (! preg_match('#/api/#', $url)) {
            $url .= '/api/v1/ingest';
        }

        return [$url, $key];
    }

    /**
     * @return array<string, mixed>
     */
    private static function payload(Throwable $e): array
    {
        $culprit = self::culprit($e);
        $file = self::relative($e->getFile());
        $message = $e->getMessage() !== '' ? $e->getMessage() : self::exceptionType($e);
        if (strlen($message) > self::MAX_MESSAGE) {
            $message = substr($message, 0, self::MAX_MESSAGE);
        }

        return array_filter([
            'event_id' => self::uuid(),
            'level' => self::level($e),
            'environment' => (string) (self::$config['environment'] ?? 'production'),
            'platform' => 'php',
            'timestamp' => gmdate('c'),
            'culprit' => $culprit,
            'server_name' => (string) ($_SERVER['SERVER_NAME'] ?? gethostname()),
            'transaction' => self::transaction(),
            'exception' => [
                'type' => self::exceptionType($e),
                'message' => $message,
                'file' => $file,
                'line' => $e->getLine(),
                'function' => $culprit,
            ],
            'stacktrace' => self::frames($e),
            'request' => self::requestContext(),
            'user' => self::userContext(),
            'runtime' => [
                'name' => 'php',
                'version' => PHP_VERSION,
                'os_name' => php_uname('s'),
                'os_version' => php_uname('r'),
            ],
            'sdk' => [
                'name' => 'bugtrack-php',
                'version' => self::VERSION,
            ],
            'extra' => [
                'error_file_details' => self::errorFileDetails($e, $file),
            ],
        ], static function ($value) {
            return $value !== null;
        });
    }

    private static function exceptionType(Throwable $e): string
    {
        if ($e instanceof ErrorException) {
            return self::severityName($e->getSeverity());
        }

        return $e::class;
    }

    private static function level(Throwable $e): string
    {
        if ($e instanceof Error) {
            return 'fatal';
        }

        if ($e instanceof ErrorException) {
            if (self::isFatalSeverity($e->getSeverity())) {
                return 'fatal';
            }
            $warning = E_WARNING | E_USER_WARNING | E_CORE_WARNING | E_COMPILE_WARNING;
            if (($e->getSeverity() & $warning) !== 0) {
                return 'warning';
            }
        }

        return 'error';
    }

    private static function isFatalSeverity(int $severity): bool
    {
        $fatal = E_ERROR | E_PARSE | E_CORE_ERROR | E_COMPILE_ERROR | E_USER_ERROR;

        return ($severity & $fatal) !== 0;
    }

    private static function severityName(int $severity): string
    {
        $names = [
            E_ERROR => 'E_ERROR',
            E_WARNING => 'E_WARNING',
            E_PARSE => 'E_PARSE',
            E_NOTICE => 'E_NOTICE',
            E_CORE_ERROR => 'E_CORE_ERROR',
            E_CORE_WARNING => 'E_CORE_WARNING',
            E_COMPILE_ERROR => 'E_COMPILE_ERROR',
            E_COMPILE_WARNING => 'E_COMPILE_WARNING',
            E_USER_ERROR => 'E_USER_ERROR',
            E_USER_WARNING => 'E_USER_WARNING',
            E_USER_NOTICE => 'E_USER_NOTICE',
            E_RECOVERABLE_ERROR => 'E_RECOVERABLE_ERROR',
            E_DEPRECATED => 'E_DEPRECATED',
            E_USER_DEPRECATED => 'E_USER_DEPRECATED',
        ];

        return $names[$severity] ?? 'ErrorException';
    }

    /**
     * @return list<array<string, mixed>>
     */
    private static function frames(Throwable $e): array
    {
        $originAbs = $e->getFile();
        $originLine = $e->getLine();
        $origin = self::relative($originAbs);
        $frames = [array_merge([
            'filename' => $origin,
            'function' => self::culprit($e),
            'lineno' => $originLine,
            'in_app' => self::isInApp($origin),
        ], self::sourceSnippet($originAbs, $originLine))];

        $added = 1;
        foreach ($e->getTrace() as $frame) {
            if (self::isLibraryCall($frame)) {
                continue;
            }
            if ($added >= self::MAX_FRAMES) {
                break;
            }
            $abs = isset($frame['file']) ? (string) $frame['file'] : '';
            $line = (int) ($frame['line'] ?? 0);
            if ($abs === $originAbs && $line === $originLine) {
                continue;
            }
            $file = $abs !== '' ? self::relative($abs) : '';
            $frames[] = array_merge([
                'filename' => $file,
                'function' => self::frameFunction($frame),
                'class' => (string) ($frame['class'] ?? ''),
                'lineno' => $line,
                'in_app' => self::isInApp($file),
            ], self::sourceSnippet($abs, $line));
            $added++;
        }

        return $frames;
    }

    private static function culprit(Throwable $e): string
    {
        foreach ($e->getTrace() as $frame) {
            if (self::isLibraryCall($frame)) {
                continue;
            }

            return self::frameFunction($frame);
        }

        return '';
    }

    /**
     * @param array<string, mixed> $frame
     */
    private static function frameFunction(array $frame): string
    {
        $function = (string) ($frame['function'] ?? '');
        if (! isset($frame['class'])) {
            return $function;
        }

        return $frame['class'].($frame['type'] ?? '::').$function;
    }

    /**
     * @param array<string, mixed> $frame
     */
    private static function isLibraryCall(array $frame): bool
    {
        $file = isset($frame['file']) ? (string) $frame['file'] : '';
        if (self::isLibraryFile($file)) {
            return true;
        }

        $class = (string) ($frame['class'] ?? '');

        return $class !== '' && str_starts_with($class, __NAMESPACE__.'\\');
    }

    private static function isLibraryFile(string $file): bool
    {
        return $file !== '' && str_replace('\\', '/', $file) === str_replace('\\', '/', __FILE__);
    }

    private static function isInApp(string $file): bool
    {
        if ($file === '') {
            return false;
        }

        $normalized = str_replace('\\', '/', $file);

        return ! str_starts_with($normalized, 'vendor/') && ! str_contains($normalized, '/vendor/');
    }

    private static function relative(string $file): string
    {
        if ($file === '') {
            return '';
        }

        $normalized = str_replace('\\', '/', $file);
        $root = trim((string) (self::$config['project_root'] ?? ''));
        $base = rtrim(str_replace('\\', '/', $root), '/').'/';

        if ($base !== '/' && str_starts_with($normalized, $base)) {
            return substr($normalized, strlen($base));
        }

        return $normalized;
    }

    /**
     * @return array{
     *     error_file: string,
     *     error_line: int,
     *     pre_context: list<string>,
     *     context_line: string,
     *     post_context: list<string>,
     *     context: list<array{line_number: int, line_content: string, is_error_line: bool}>
     * }
     */
    private static function errorFileDetails(Throwable $e, string $relativeFile): array
    {
        $abs = $e->getFile();
        $line = $e->getLine();
        $snippet = self::sourceSnippet($abs, $line);

        return [
            'error_file' => $relativeFile,
            'error_line' => $line,
            'pre_context' => $snippet['pre_context'],
            'context_line' => $snippet['context_line'],
            'post_context' => $snippet['post_context'],
            'context' => self::codeContext($abs, $line),
        ];
    }

    /**
     * @return array{pre_context: list<string>, context_line: string, post_context: list<string>}
     */
    private static function sourceSnippet(string $file, int $line, int $around = self::CONTEXT_LINES): array
    {
        $empty = [
            'pre_context' => [],
            'context_line' => '',
            'post_context' => [],
        ];

        if ($file === '' || $line < 1 || self::isLibraryFile($file)) {
            return $empty;
        }

        $lines = @file($file);
        if ($lines === false || ! isset($lines[$line - 1])) {
            return $empty;
        }

        $start = max(1, $line - $around);
        $end = min(count($lines), $line + $around);
        $pre = [];
        $post = [];

        for ($n = $start; $n < $line; $n++) {
            $pre[] = rtrim($lines[$n - 1], "\r\n");
        }

        for ($n = $line + 1; $n <= $end; $n++) {
            $post[] = rtrim($lines[$n - 1], "\r\n");
        }

        return [
            'pre_context' => $pre,
            'context_line' => rtrim($lines[$line - 1], "\r\n"),
            'post_context' => $post,
        ];
    }

    /**
     * @return list<array{line_number: int, line_content: string, is_error_line: bool}>
     */
    private static function codeContext(string $file, int $errorLine, int $around = self::CONTEXT_LINES): array
    {
        $snippet = self::sourceSnippet($file, $errorLine, $around);
        $context = [];
        $number = max(1, $errorLine - count($snippet['pre_context']));

        foreach ($snippet['pre_context'] as $text) {
            $context[] = [
                'line_number' => $number,
                'line_content' => $text,
                'is_error_line' => false,
            ];
            $number++;
        }

        if ($snippet['context_line'] !== '' || $errorLine > 0) {
            $context[] = [
                'line_number' => $errorLine,
                'line_content' => $snippet['context_line'],
                'is_error_line' => true,
            ];
            $number = $errorLine + 1;
        }

        foreach ($snippet['post_context'] as $text) {
            $context[] = [
                'line_number' => $number,
                'line_content' => $text,
                'is_error_line' => false,
            ];
            $number++;
        }

        return $context;
    }

    /**
     * @return array<string, mixed>|null
     */
    private static function requestContext(): ?array
    {
        if (self::isCli()) {
            return null;
        }

        $method = (string) ($_SERVER['REQUEST_METHOD'] ?? 'GET');
        $https = (string) ($_SERVER['HTTPS'] ?? '');
        $scheme = ($https !== '' && strtolower($https) !== 'off') ? 'https' : 'http';
        $host = (string) ($_SERVER['HTTP_HOST'] ?? ($_SERVER['SERVER_NAME'] ?? 'localhost'));

        return [
            'method' => $method,
            'url' => $scheme.'://'.$host.self::requestPath(),
        ];
    }

    private static function transaction(): ?string
    {
        if (self::isCli()) {
            return null;
        }

        $method = strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET'));

        return $method.' '.self::requestPath();
    }

    private static function requestPath(): string
    {
        $uri = (string) ($_SERVER['REQUEST_URI'] ?? '/');
        $path = parse_url($uri, PHP_URL_PATH);
        if (! is_string($path) || $path === '') {
            return '/';
        }

        return $path;
    }

    private static function isCli(): bool
    {
        return PHP_SAPI === 'cli' || PHP_SAPI === 'phpdbg';
    }

    /**
     * @return array<string, mixed>|null
     */
    private static function userContext(): ?array
    {
        if (self::$user === null || self::$user === []) {
            return null;
        }

        return self::$user;
    }

    private static function uuid(): string
    {
        $bytes = random_bytes(16);
        $bytes[6] = chr((ord($bytes[6]) & 0x0F) | 0x40);
        $bytes[8] = chr((ord($bytes[8]) & 0x3F) | 0x80);

        return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($bytes), 4));
    }

    /**
     * @param array<string, mixed> $payload
     */
    private static function send(string $url, string $key, array $payload): void
    {
        $body = json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
        if ($body === false) {
            return;
        }

        $curl = curl_init();
        if ($curl === false) {
            return;
        }

        curl_setopt_array($curl, [
            CURLOPT_URL => $url,
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => $body,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CONNECTTIMEOUT_MS => (int) (self::$config['connect_timeout_ms'] ?? 2000),
            CURLOPT_TIMEOUT_MS => (int) (self::$config['timeout_ms'] ?? 3000),
            CURLOPT_HTTPHEADER => [
                'Content-Type: application/json',
                'Accept: application/json',
                'X-BugTrack-Key: '.$key,
            ],
        ]);
        $response = curl_exec($curl);
        $status = (int) curl_getinfo($curl, CURLINFO_HTTP_CODE);
        self::$lastHttpStatus = $status;
        curl_close($curl);

        if (self::envString('BUGTRACK_TRACE') === '1') {
            $text = is_string($response) ? $response : '';
            fwrite(STDERR, 'bugtrack-php http '.$status.' '.$text.PHP_EOL);
        }
    }

    private static function envString(string $name): string
    {
        $value = getenv($name);

        return $value === false ? '' : trim($value);
    }

    private static function envBool(string $name, bool $default): bool
    {
        $value = getenv($name);
        if ($value === false || trim($value) === '') {
            return $default;
        }

        return ! in_array(strtolower(trim($value)), ['0', 'false', 'off', 'no'], true);
    }

    private static function envInt(string $name, int $default): int
    {
        $value = self::envString($name);
        if ($value === '' || ! is_numeric($value)) {
            return $default;
        }

        return (int) $value;
    }
}
