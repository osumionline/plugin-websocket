<?php declare(strict_types=1);

namespace Osumi\OsumiFramework\Plugins;

use Closure;
use Throwable;

/** @internal Single sink for plugin-owned diagnostic messages. */
final class OWebsocketLogger {
    /** @var null|Closure(string,string,string):void */
    private static ?Closure $logger = null;
    private static bool $writing = false;

    /**
     * Install or restore the default synchronous log sink.
     * @param Closure|null $logger Isolated application callback, or null.
     * @return void
     */
    public static function setLogger(?Closure $logger): void {
        self::$logger = $logger;
    }

    /**
     * Report a fixed event and safe message without credentials or raw input.
     * Callers must never interpolate arbitrary user data or exception contents.
     * Nested logging from a sink is ignored to prevent recursive failures.
     * @param string $level Log severity (debug or error).
     * @param string $event Stable machine-readable event code.
     * @param string $message Safe human-readable description.
     * @return void
     */
    public static function write(string $level, string $event, string $message): void {
        if (self::$writing) {
            return;
        }
        self::$writing = true;
        try {
            if (self::$logger !== null) {
                try {
                    (self::$logger)($level, $event, $message);
                    return;
                } catch (Throwable) {
                    self::defaultSink('error', 'Custom logger failed.');
                }
            }
            self::defaultSink($level, $message);
        } finally {
            self::$writing = false;
        }
    }

    /**
     * Preserve CLI debug output and PHP's error log without propagating failures.
     * @param string $level Log severity.
     * @param string $message Already sanitized diagnostic message.
     * @return void
     */
    private static function defaultSink(string $level, string $message): void {
        try {
            $line = '[OWebsocket] ' . $message;
            if ($level === 'debug') {
                echo $line . PHP_EOL;
            } else {
                error_log($line);
            }
        } catch (Throwable) {
            // No safe secondary reporting channel is guaranteed.
        }
    }
}
