<?php

/**
 * Phlix hub component: Logger.
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MPL-2.0
 */

declare(strict_types=1);

namespace Phlix\Hub\Common\Logger;

use Monolog\Handler\HandlerInterface;
use Monolog\Handler\RotatingFileHandler;
use Monolog\Handler\StreamHandler;
use Monolog\Handler\WhatFailureGroupHandler;
use Monolog\Level;
use Monolog\Logger;
use Monolog\LogRecord;
use Monolog\Processor\PsrLogMessageProcessor;

/**
 * Structured logger built on top of Monolog 3.
 *
 * Wraps a {@see Logger} with channel-aware configuration. Each instance
 * is bound to one log channel and writes to the handlers configured in
 * `config/logger.php`.
 *
 * Posture parity with the `phlix-server` sibling
 * (`Phlix\Common\Logger\StructuredLogger`) is law, not aspiration — the
 * S-hub-once-06 parity step. What the two classes now share: the per-Fiber
 * recursion-guard comment driving `useLoggingLoopDetection(false)` (kept in
 * lockstep — the one law that stays byte-shared apart from hub's
 * relay-reconnect tail sentence), the `mapLevel()` severity table, the
 * `handlers.*` config slice shape (`type`/`path`/`level`/`max_files` and
 * their defaults) extended by the `channels` routing gate, the automatic
 * `$context['channel']` stamp on every record, the `WhatFailureGroupHandler`
 * wrapper around every routed handler (the PHP 8.5 + Swoole process-global
 * `set_error_handler` disarm), the `size_rotating` byte-bounded handler
 * type, a global `HUB_LOG_LEVEL` floor override reaching every level-driven
 * handler (server: `PHLIX_LOG_LEVEL`), the config-gated `request_id`
 * processor, and numeric-string tolerance for integer options. What exists
 * ONLY on the hub, with no server counterpart: the config-gated `user_id`
 * processor — this step's acceptance item — which honestly stamps null
 * under the hub's session-less Workerman runtime, whereas the server
 * deliberately retired its former session-superglobal user_id arm
 * (phlix-server-platform-053: no code path starts a PHP session there, so
 * a user_id is NEVER harvested from ambient globals; callers that know the
 * subject pass it as explicit context, cf. AuditLogger); and the one-time
 * `error_log` warnings on unknown handler-type/level fallbacks — the
 * server twin falls back silently, the hub's acceptance mandates the
 * warning. What still
 * exists ONLY on the server: the PSR-3 `LoggerInterface` surface
 * (`Stringable` messages, `mixed` levels normalised via `resolveLevel`) —
 * deliberately NOT adopted here; hub's typed `string`/`Level` methods stay;
 * the per-handler `env` routing gate (hub ships no env-gated handlers), the
 * legacy `error`/`audit` handler types, and the boot-time verbose-floor
 * disclosure wiring. Cross-repo logging changes must audit ALL THREE
 * feature lists — shared, hub-only, server-only — before assuming parity.
 *
 * @package Phlix\Hub\Common\Logger
  *
 * @api Test seam: substituted by createMock()/hand-written subclasses in tests/.
 */
class StructuredLogger
{
    /**
     * Process-global verbosity floor knob. The name is the same literal
     * `config/logger.php` reads for the primary channel; `LogChannels` stays
     * const-free so the two files agree on the string, not on a shared class.
     */
    private const string LEVEL_ENV = 'HUB_LOG_LEVEL';

    /**
     * Exactly the vocabulary {@see mapLevel()} understands, one entry per
     * named arm — kept in lockstep with the server twin's list.
     *
     * @var list<string>
     */
    private const array LEVEL_NAMES = [
        'debug',
        'info',
        'notice',
        'warning',
        'warn',
        'error',
        'critical',
        'alert',
        'emergency',
    ];

    /**
     * Ledger of fallback warnings already emitted, keyed `kind:value`. The
     * fallback still degrades per handler; only the SHOUTING is one-time, so
     * a mis-set config cannot flood the error log on every worker boot.
     *
     * @var array<string, true>
     */
    private static array $warnedFallbacks = [];

    private Logger $logger;

    private string $channel;

    /** @var array<array-key, mixed> */
    private array $config;

    /**
     * Build a logger for the given channel using the loaded logger config.
     *
     * @param string                  $channel Channel name (see {@see LogChannels}).
     * @param array<array-key, mixed> $config  The loaded logger config array.
     *
     */
    public function __construct(string $channel, array $config)
    {
        $this->channel = $channel;
        $this->config = $config;
        $this->logger = new Logger($channel);

        // Monolog's infinite-loop guard tracks recursion depth per PHP Fiber, but
        // Swoole coroutines are NOT Fibers — so it falls back to a single shared
        // counter on this (container-singleton) logger. Under SWOOLE_HOOK_ALL a
        // handler's file write yields the coroutine mid-addRecord, letting a
        // concurrent coroutine re-enter the same logger instance; the shared
        // counter then reaches 3 and Monolog falsely "detects an infinite logging
        // loop" and DROPS the record (seen as bursts of "A possible infinite
        // logging loop was detected and aborted" during relay reconnects). No
        // handler or processor here emits its own log, so there is no real cycle
        // to detect — disable the guard so concurrent coroutine logging is safe.
        $this->logger->useLoggingLoopDetection(false);

        $this->setupHandlers();
        $this->setupProcessors();
    }

    /**
     * Pushes one wrapped, channel-routed handler per entry in the `handlers`
     * config slice.
     *
     * @return void
     */
    private function setupHandlers(): void
    {
        /** @var mixed $handlers */
        $handlers = $this->config['handlers'] ?? [];
        if (!is_array($handlers)) {
            return;
        }

        foreach ($handlers as $handlerConfig) {
            if (!is_array($handlerConfig)) {
                continue;
            }

            if (!$this->handlerAppliesToChannel($handlerConfig)) {
                continue;
            }

            $handler = $this->createHandler($handlerConfig);

            // Same disarm as the server twin (S-hub-once-06 parity): under
            // PHP 8.5 + Swoole, Monolog's StreamHandler installs a temporary
            // process-global set_error_handler around the fwrite window and
            // THROWS "Writing to the log file failed" if ANY diagnostic is
            // captured during it — including an unrelated coroutine's
            // E_DEPRECATED landing inside that window, because
            // set_error_handler is process-global, not coroutine-local.
            // Without the wrap a spurious throw becomes an unhandled worker
            // exception at the worst possible moment. The fwrite itself has
            // already landed by then, so swallowing the exception loses no
            // record; WhatFailureGroupHandler delegates isHandling() to its
            // inner handler, so routing stays exact.
            $this->logger->pushHandler(new WhatFailureGroupHandler([$handler]));
        }
    }

    /**
     * Does this handler's optional `channels` gate include the bound channel?
     *
     * A missing, empty, or malformed gate means "every channel" — the
     * historical hub behaviour, preserved: config written before the routing
     * gate existed keeps writing exactly where it did.
     *
     * @param array<array-key, mixed> $config Handler config.
     */
    private function handlerAppliesToChannel(array $config): bool
    {
        /** @var mixed $channels */
        $channels = $config['channels'] ?? null;
        if (!is_array($channels) || $channels === []) {
            return true;
        }

        return in_array($this->channel, $channels, true);
    }

    /**
     * Create a Monolog handler from a config slice.
     *
     * @param array<array-key, mixed> $config Handler config.
     *
     * @return HandlerInterface The instantiated handler.
     */
    private function createHandler(array $config): HandlerInterface
    {
        $type = self::stringOption($config, 'type', 'rotating_file');
        $path = self::stringOption($config, 'path', 'php://stdout');

        // The HUB_LOG_LEVEL floor wins over the per-handler configured level
        // for every level-driven handler — the one operator verbosity knob
        // reaches the hub/relay/audit channels, not just the primary file
        // (server twin: PHLIX_LOG_LEVEL, R3-08). Fail-soft: an unset or
        // unrecognised env value leaves each handler's config level in place;
        // config/logger.php already fail-louds the boot on a malformed env
        // level, so this only guards hand-built config arrays.
        $level = $this->mapLevel(self::envLevelOverride() ?? self::stringOption($config, 'level', 'debug'));

        return match ($type) {
            'rotating_file' => new RotatingFileHandler($path, self::intOption($config, 'max_files', 30), $level),
            'stream' => new StreamHandler($path, $level),
            // Day counts cap file NUMBERS, not their size; this type caps
            // bytes directly (server S130 twin, S-hub-once-06). Defaults
            // bound a handler to (14 + 1) * 16 MB worst case.
            'size_rotating' => new SizeRotatingFileHandler(
                $path,
                self::intOption($config, 'max_files', 14),
                self::intOption($config, 'max_file_size_mb', 16) * 1024 * 1024,
                $level,
            ),
            default => self::stdoutFallback($type),
        };
    }

    /**
     * Fallback for an unresolvable handler type: stdout stream at debug,
     * loudly, once per distinct bad type.
     */
    private static function stdoutFallback(string $type): StreamHandler
    {
        self::warnOnce(
            'type',
            $type,
            sprintf('hub logger: unknown handler type "%s"; falling back to the stdout stream handler', $type),
        );

        return new StreamHandler('php://stdout', Level::Debug);
    }

    /**
     * Register the standard log processors.
     *
     * The PSR message processor is unconditional. `request_id` is
     * config-gated exactly like the server twin: it stamps `$extra[...]`
     * per record only when its key is truthy in the `processors` config
     * slice. `user_id` shares that config-gate shape but the processor is
     * HUB-ONLY acceptance surface — the server retired its former
     * session-superglobal user_id arm (phlix-server-platform-053), so the
     * two repos' processor sets intentionally differ; see the class
     * docblock's hub-only list.
     *
     * @return void
     */
    private function setupProcessors(): void
    {
        $this->logger->pushProcessor(new PsrLogMessageProcessor());

        /** @var mixed $processors */
        $processors = $this->config['processors'] ?? [];
        if (!is_array($processors)) {
            return;
        }

        if (!empty($processors['request_id'])) {
            $this->logger->pushProcessor(static function (LogRecord $record): LogRecord {
                $extra = $record->extra;
                $extra['request_id'] = self::resolveRequestId();

                return $record->with(extra: $extra);
            });
        }

        if (!empty($processors['user_id'])) {
            $this->logger->pushProcessor(static function (LogRecord $record): LogRecord {
                $extra = $record->extra;
                $extra['user_id'] = self::resolveUserId();

                return $record->with(extra: $extra);
            });
        }
    }

    /**
     * Correlate records with the request that made them: an inbound
     * X-Request-Id header when one is present (Workerman's HTTP layer
     * publishes request headers into $_SERVER per request), else a fresh
     * per-record id so every line still carries something joinable.
     */
    private static function resolveRequestId(): string
    {
        /** @var mixed $header */
        $header = $_SERVER['HTTP_X_REQUEST_ID'] ?? null;
        if (is_string($header) && $header !== '') {
            return $header;
        }

        return uniqid('req-');
    }

    /**
     * Stamp the acting user when one is resolvable from $_SESSION. The
     * lookup shape (string kept, int/float cast, anything else null) is
     * identical to the server twin's RETIRED pre-platform-053 arm — named
     * here as the source of the SHAPE only: this processor itself is
     * hub-only acceptance surface (S-hub-once-06), and the server today
     * NEVER harvests ambient globals, passing user context explicitly.
     * The hub's Workerman runtime populates no superglobal sessions, so
     * in the shipped configuration this honestly stamps null until a
     * session-backed surface exists; the gate is config-side.
     */
    private static function resolveUserId(): ?string
    {
        /** @var mixed $userId */
        $userId = isset($_SESSION['user_id']) ? $_SESSION['user_id'] : null;

        if (is_string($userId)) {
            return $userId;
        }
        if (is_int($userId) || is_float($userId)) {
            return (string) $userId;
        }

        return null;
    }

    /**
     * Read the process-global floor knob, fail-soft.
     */
    private static function envLevelOverride(): ?string
    {
        $raw = getenv(self::LEVEL_ENV);
        if (!is_string($raw) || trim($raw) === '') {
            return null;
        }

        $name = strtolower(trim($raw));

        return in_array($name, self::LEVEL_NAMES, true) ? $name : null;
    }

    /**
     * @param array<array-key, mixed> $config
     */
    private static function stringOption(array $config, string $key, string $default): string
    {
        /** @var mixed $value */
        $value = $config[$key] ?? $default;

        return is_string($value) ? $value : $default;
    }

    /**
     * @param array<array-key, mixed> $config
     */
    private static function intOption(array $config, string $key, int $default): int
    {
        /** @var mixed $value */
        $value = $config[$key] ?? $default;

        if (is_int($value)) {
            return $value;
        }
        if (is_string($value) && is_numeric($value)) {
            return (int) $value;
        }

        return $default;
    }

    /**
     * Emit `$message` at most once per distinct (kind, value) pair.
     */
    private static function warnOnce(string $kind, string $value, string $message): void
    {
        $key = $kind . ':' . strtolower($value);
        if (isset(self::$warnedFallbacks[$key])) {
            return;
        }
        self::$warnedFallbacks[$key] = true;

        error_log($message);
    }

    /**
     * Map a string level to the matching Monolog {@see Level}.
     *
     * @param string $level Case-insensitive level name.
     *
     * @return Level The mapped Monolog level (defaults to INFO).
     */
    private function mapLevel(string $level): Level
    {
        return match (strtolower($level)) {
            'debug' => Level::Debug,
            'info' => Level::Info,
            'notice' => Level::Notice,
            'warning', 'warn' => Level::Warning,
            'error' => Level::Error,
            'critical' => Level::Critical,
            'alert' => Level::Alert,
            'emergency' => Level::Emergency,
            default => self::infoFallback($level),
        };
    }

    /**
     * Fallback for an unresolvable level name: INFO, loudly, once per
     * distinct bad name.
     */
    private static function infoFallback(string $level): Level
    {
        self::warnOnce(
            'level',
            $level,
            sprintf('hub logger: unrecognised log level "%s"; falling back to info', $level),
        );

        return Level::Info;
    }

    /**
     * Emergency log.
     *
     * @param string               $message Log message.
     * @param array<string, mixed> $context Context.
     */
    public function emergency(string $message, array $context = []): void
    {
        $this->log(Level::Emergency, $message, $context);
    }

    /**
     * Alert log.
     *
     * @param string               $message Log message.
     * @param array<string, mixed> $context Context.
     */
    public function alert(string $message, array $context = []): void
    {
        $this->log(Level::Alert, $message, $context);
    }

    /**
     * Critical log.
     *
     * @param string               $message Log message.
     * @param array<string, mixed> $context Context.
     */
    public function critical(string $message, array $context = []): void
    {
        $this->log(Level::Critical, $message, $context);
    }

    /**
     * Error log.
     *
     * @param string               $message Log message.
     * @param array<string, mixed> $context Context.
     */
    public function error(string $message, array $context = []): void
    {
        $this->log(Level::Error, $message, $context);
    }

    /**
     * Warning log.
     *
     * @param string               $message Log message.
     * @param array<string, mixed> $context Context.
     */
    public function warning(string $message, array $context = []): void
    {
        $this->log(Level::Warning, $message, $context);
    }

    /**
     * Notice log.
     *
     * @param string               $message Log message.
     * @param array<string, mixed> $context Context.
     */
    public function notice(string $message, array $context = []): void
    {
        $this->log(Level::Notice, $message, $context);
    }

    /**
     * Info log.
     *
     * @param string               $message Log message.
     * @param array<string, mixed> $context Context.
     */
    public function info(string $message, array $context = []): void
    {
        $this->log(Level::Info, $message, $context);
    }

    /**
     * Debug log.
     *
     * @param string               $message Log message.
     * @param array<string, mixed> $context Context.
     */
    public function debug(string $message, array $context = []): void
    {
        $this->log(Level::Debug, $message, $context);
    }

    /**
     * Log at an arbitrary level. Auto-tags context with the channel name.
     *
     * @param Level                $level   Monolog level.
     * @param string               $message Log message.
     * @param array<string, mixed> $context Context.
     */
    public function log(Level $level, string $message, array $context = []): void
    {
        $context['channel'] = $this->channel;
        $this->logger->log($level, $message, $context);
    }
}
