<?php

namespace ClarionApp\HttpQueue\Tests\Support;

/**
 * A local HTTP server for the streamed-request tests, run as a child PHP
 * process on 127.0.0.1.
 *
 * router(): PHP's built-in server with stream-stand-in.php as its router.
 * rawSocket($mode): raw-socket-stand-in.php, which answers one connection
 * with response headers and then resets it (see that file for the modes).
 *
 * Every child has a hard time limit: it is started under `timeout` (killed
 * after LIFETIME_SECONDS whatever happens), the scripts limit themselves
 * too, and stop() (called from the test's tearDown and from the
 * destructor) terminates it and kills it if it is still alive after
 * STOP_GRACE_SECONDS. A stand-in that hangs therefore fails its test
 * instead of holding up the suite.
 *
 * This file declares no function or constant outside the class, so the
 * router can require it for the bodies it serves.
 */
final class StandInServer
{
    public const LIFETIME_SECONDS = 30;
    private const START_SECONDS = 5;
    private const STOP_GRACE_SECONDS = 2;

    /** @var resource|null */
    private $process;

    /** @var array<int, resource> */
    private array $pipes = [];

    private int $port = 0;

    private function __construct()
    {
    }

    /** The body `/ok` answers with: 40 numbered lines, 1 600 bytes. */
    public static function okBody(): string
    {
        $body = '';
        for ($i = 1; $i <= 40; $i++) {
            $body .= sprintf("stand-in line %04d %s\n", $i, str_repeat(chr(96 + ($i % 26) + 1), 20));
        }

        return $body;
    }

    /** The body `/error` answers with, under status 500. */
    public static function errorBody(): string
    {
        return '{"error":"stand-in failure","code":"E_STAND_IN"}';
    }

    /** The part of a body the raw socket sends before it resets: 600 bytes. */
    public static function partBody(): string
    {
        return str_repeat('0123456789', 60);
    }

    /** The length the raw socket announces, longer than what it sends. */
    public static function announcedLength(): int
    {
        return 4096;
    }

    public static function router(): self
    {
        $port = self::freePort();
        $server = new self();
        $server->port = $port;
        $server->spawn([PHP_BINARY, '-S', "127.0.0.1:{$port}", __DIR__.'/stream-stand-in.php'], false);

        $deadline = microtime(true) + self::START_SECONDS;
        while (microtime(true) < $deadline) {
            $probe = @fsockopen('127.0.0.1', $port, $errno, $error, 0.2);
            if ($probe !== false) {
                fclose($probe);

                return $server;
            }
            usleep(50_000);
        }

        $server->stop();
        throw new \RuntimeException("The stand-in server did not answer on port {$port} within ".self::START_SECONDS.' s.');
    }

    public static function rawSocket(string $mode): self
    {
        $server = new self();
        $server->spawn([PHP_BINARY, __DIR__.'/raw-socket-stand-in.php', $mode], true);

        // The child binds port 0 and writes the port it got on its first line.
        stream_set_blocking($server->pipes[1], false);
        $line = '';
        $deadline = microtime(true) + self::START_SECONDS;
        while (!str_contains($line, "\n") && microtime(true) < $deadline) {
            $read = [$server->pipes[1]];
            $write = $except = null;
            if (stream_select($read, $write, $except, 0, 100_000) > 0) {
                $chunk = fread($server->pipes[1], 64);
                if ($chunk === false || ($chunk === '' && feof($server->pipes[1]))) {
                    break;
                }
                $line .= $chunk;
            }
        }

        if (!preg_match('/^(\d+)\n/', $line, $match)) {
            $server->stop();
            throw new \RuntimeException('The raw-socket stand-in did not report its port: '.var_export($line, true));
        }

        $server->port = (int) $match[1];

        return $server;
    }

    public function url(string $path): string
    {
        return "http://127.0.0.1:{$this->port}{$path}";
    }

    public function stop(): void
    {
        if ($this->process === null) {
            return;
        }

        $status = proc_get_status($this->process);
        if ($status['running']) {
            proc_terminate($this->process, 15);
            $deadline = microtime(true) + self::STOP_GRACE_SECONDS;
            while (microtime(true) < $deadline && proc_get_status($this->process)['running']) {
                usleep(20_000);
            }
            if (proc_get_status($this->process)['running']) {
                proc_terminate($this->process, 9);
            }
        }

        foreach ($this->pipes as $pipe) {
            if (is_resource($pipe)) {
                fclose($pipe);
            }
        }
        $this->pipes = [];
        proc_close($this->process);
        $this->process = null;
    }

    public function __destruct()
    {
        $this->stop();
    }

    /** @param list<string> $command */
    private function spawn(array $command, bool $readStdout): void
    {
        $timeout = self::timeoutBinary();
        if ($timeout !== null) {
            // `timeout` passes the TERM that stop() sends on to the child.
            $command = [$timeout, '--kill-after='.self::STOP_GRACE_SECONDS, (string) self::LIFETIME_SECONDS, ...$command];
        }

        $descriptors = [
            0 => ['file', '/dev/null', 'r'],
            1 => $readStdout ? ['pipe', 'w'] : ['file', '/dev/null', 'w'],
            2 => ['file', '/dev/null', 'w'],
        ];

        $process = proc_open($command, $descriptors, $pipes, __DIR__);
        if (!is_resource($process)) {
            throw new \RuntimeException('Could not start the stand-in: '.implode(' ', $command));
        }

        $this->process = $process;
        $this->pipes = $pipes;
    }

    private static function freePort(): int
    {
        $socket = stream_socket_server('tcp://127.0.0.1:0', $errno, $error);
        if ($socket === false) {
            throw new \RuntimeException("No free port: {$error}");
        }
        $name = stream_socket_get_name($socket, false);
        fclose($socket);

        return (int) substr((string) $name, strrpos((string) $name, ':') + 1);
    }

    private static function timeoutBinary(): ?string
    {
        foreach (explode(PATH_SEPARATOR, (string) getenv('PATH')) as $directory) {
            if ($directory !== '' && is_executable($directory.'/timeout')) {
                return $directory.'/timeout';
            }
        }

        return null;
    }
}
