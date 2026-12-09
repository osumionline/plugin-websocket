<?php declare(strict_types=1);

namespace Osumi\OsumiFramework\Plugins\Tests\Fixtures\Network;

use FilesystemIterator;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use RuntimeException;

/** Owns a child server process and its private temporary directory. */
final class LocalServer {
    /** @var resource|null */
    private mixed $process = null;
    private string $root;
    private string $log;
    private ?int $exitCode = null;
    public int $port = 0;

    /**
     * Start a server subprocess; ensure cleanup if startup fails.
     * @param bool $legacy Whether to invoke the original public start().
     * @param int $port Preselected port for legacy start; otherwise zero.
     * @return void
     */
    public function __construct(bool $legacy = false, int $port = 0) {
        $this->root = sys_get_temp_dir() . '/ofw-ws-network-' . bin2hex(random_bytes(12));
        $this->log = $this->root . '/process.log';
        if (!mkdir($this->root, 0700, true)) {
            throw new RuntimeException('Cannot create test directory.');
        }
        try {
            $this->process = proc_open(
                [PHP_BINARY, __DIR__ . '/server.php', $legacy ? 'legacy' : 'dispatch', $this->root, (string) $port],
                [0 => ['pipe', 'r'], 1 => ['file', $this->log, 'w'], 2 => ['redirect', 1]],
                $pipes,
                null,
                null,
                ['bypass_shell' => true]
            );
            if (!is_resource($this->process)) {
                throw new RuntimeException('Cannot start PHP fixture.');
            }
            fclose($pipes[0]);
            $deadline = microtime(true) + 5.0;
            $prefix = $legacy ? 'STARTING' : 'READY';
            do {
                $output = $this->output();
                if (preg_match('/^' . $prefix . ' (\d+)\r?$/m', $output, $matches) === 1) {
                    $this->port = (int) $matches[1];
                    if ($this->port > 0) {
                        return;
                    }
                }
                if (!$this->running()) {
                    throw new RuntimeException('Server exited during startup: ' . $output);
                }
                usleep(10000);
            } while (microtime(true) < $deadline);
            throw new RuntimeException('Server startup timed out: ' . $this->output());
        } catch (\Throwable $e) {
            $this->stop();
            throw $e;
        }
    }

    /**
     * Read the bounded fixture log.
     * @return string Captured stdout and stderr.
     */
    public function output(): string {
        return is_file($this->log) ? (string) file_get_contents($this->log, false, null, 0, 65536) : '';
    }

    /**
     * Check process status and retain the exit code.
     * @return bool Whether the subprocess remains alive.
     */
    public function running(): bool {
        if (!is_resource($this->process)) {
            return false;
        }
        $status = proc_get_status($this->process);
        if (!$status['running'] && $status['exitcode'] >= 0) {
            $this->exitCode = $status['exitcode'];
        }
        return $status['running'];
    }

    /**
     * Await the expected child exit, never indefinitely.
     * @return int Exit code reported by PHP.
     */
    public function awaitExit(): int {
        $deadline = microtime(true) + 5.0;
        while ($this->running()) {
            if (microtime(true) >= $deadline) {
                throw new RuntimeException('Expected child exit did not occur: ' . $this->output());
            }
            usleep(10000);
        }
        return $this->exitCode ?? -1;
    }

    /**
     * Connect locally, retrying only while the child is starting.
     * @return resource Connected TCP stream.
     */
    public function connect() {
        $deadline = microtime(true) + 5.0;
        do {
            if (!$this->running()) {
                throw new RuntimeException('Server stopped before connection: ' . $this->output());
            }
            $stream = @stream_socket_client('tcp://127.0.0.1:' . $this->port, $errno, $error, 0.2);
            if (is_resource($stream)) {
                stream_set_timeout($stream, 2);
                return $stream;
            }
            usleep(10000);
        } while (microtime(true) < $deadline);
        throw new RuntimeException('Local connection timed out: ' . $this->output());
    }

    /**
     * Terminate the owned process and remove its temporary files.
     * @return void
     */
    public function stop(): void {
        try {
            if (is_resource($this->process)) {
                if ($this->running()) {
                    proc_terminate($this->process);
                    $deadline = microtime(true) + 1.0;
                    while ($this->running() && microtime(true) < $deadline) {
                        usleep(10000);
                    }
                    if ($this->running()) {
                        proc_terminate($this->process, 9);
                    }
                }
                proc_close($this->process);
                $this->process = null;
            }
        } finally {
            if (is_dir($this->root)) {
                $entries = new RecursiveIteratorIterator(
                    new RecursiveDirectoryIterator($this->root, FilesystemIterator::SKIP_DOTS),
                    RecursiveIteratorIterator::CHILD_FIRST
                );
                foreach ($entries as $entry) {
                    if ($entry->isDir() && !$entry->isLink()) {
                        rmdir($entry->getPathname());
                    } else {
                        unlink($entry->getPathname());
                    }
                }
                rmdir($this->root);
            }
        }
    }
}
