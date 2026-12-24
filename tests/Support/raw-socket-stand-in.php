<?php

// A one-connection HTTP stand-in that fails a response mid-body, started by
// StandInServer::rawSocket(). It binds 127.0.0.1 port 0, writes the port on
// its first output line, accepts one connection, reads the request headers
// and answers 200 with a Content-Length longer than what it sends:
//   reset-before-body  the headers only
//   reset-after-part   the headers and StandInServer::partBody()
// It then waits RESET_DELAY_MS, so the client has read the headers (and the
// part) and is waiting for more, and resets the connection (SO_LINGER 0),
// which makes the client's next read fail. It exits on its own after
// DEADLINE_SECONDS whatever happens.

require __DIR__.'/StandInServer.php';

use ClarionApp\HttpQueue\Tests\Support\StandInServer;

const DEADLINE_SECONDS = 10;
const RESET_DELAY_MS = 300;

set_time_limit(DEADLINE_SECONDS);
$deadline = microtime(true) + DEADLINE_SECONDS;

$mode = $argv[1] ?? '';
if (!in_array($mode, ['reset-before-body', 'reset-after-part'], true)) {
    fwrite(STDERR, "unknown mode {$mode}\n");
    exit(2);
}

$listener = socket_create(AF_INET, SOCK_STREAM, SOL_TCP);
socket_set_option($listener, SOL_SOCKET, SO_REUSEADDR, 1);
socket_bind($listener, '127.0.0.1', 0);
socket_listen($listener, 1);
socket_getsockname($listener, $address, $port);
fwrite(STDOUT, $port."\n");
fflush(STDOUT);

$connection = null;
while ($connection === null && microtime(true) < $deadline) {
    $read = [$listener];
    $write = $except = null;
    if (socket_select($read, $write, $except, 0, 100_000) > 0) {
        $connection = socket_accept($listener) ?: null;
    }
}
if ($connection === null) {
    exit(3);
}

$request = '';
while (!str_contains($request, "\r\n\r\n") && microtime(true) < $deadline) {
    $read = [$connection];
    $write = $except = null;
    if (socket_select($read, $write, $except, 0, 100_000) > 0) {
        $chunk = socket_read($connection, 8192);
        if ($chunk === false || $chunk === '') {
            break;
        }
        $request .= $chunk;
    }
}

$response = "HTTP/1.1 200 OK\r\n"
    ."Content-Type: text/plain\r\n"
    .'Content-Length: '.StandInServer::announcedLength()."\r\n"
    ."Connection: close\r\n\r\n";
if ($mode === 'reset-after-part') {
    $response .= StandInServer::partBody();
}
socket_write($connection, $response);

usleep(RESET_DELAY_MS * 1000);

socket_set_option($connection, SOL_SOCKET, SO_LINGER, ['l_onoff' => 1, 'l_linger' => 0]);
socket_close($connection);
socket_close($listener);
exit(0);
