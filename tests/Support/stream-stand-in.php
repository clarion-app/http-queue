<?php

// Router for PHP's built-in server, started by StandInServer::router().
// The answer is chosen by path:
//   /ok     200 with StandInServer::okBody(), longer than one 512-byte read
//   /error  500 with StandInServer::errorBody()
//   /echo   200 with the request's method, headers and body as JSON
// Anything else answers 404.

require __DIR__.'/StandInServer.php';

use ClarionApp\HttpQueue\Tests\Support\StandInServer;

set_time_limit(5);

$path = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH);

switch ($path) {
    case '/ok':
        header('Content-Type: text/plain');
        echo StandInServer::okBody();
        break;

    case '/error':
        http_response_code(500);
        header('Content-Type: application/json');
        echo StandInServer::errorBody();
        break;

    case '/echo':
        header('Content-Type: application/json');
        echo json_encode([
            'method' => $_SERVER['REQUEST_METHOD'] ?? '',
            'headers' => getallheaders(),
            'body' => file_get_contents('php://input'),
        ]);
        break;

    default:
        http_response_code(404);
        echo 'not found';
}
