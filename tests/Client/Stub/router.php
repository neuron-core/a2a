<?php

declare(strict_types=1);

/**
 * Router for the PHP built-in server that StreamTransportTest starts: each path plays one kind of answer.
 * Output is not buffered, so each flush() sends what was written.
 */

while (\ob_get_level() > 0) {
    \ob_end_flush();
}

/**
 * Sends each event at once, 300 ms apart. With ?chunked the body is framed by hand as a chunked transfer
 * encoding, as most web servers send a streamed body over HTTP/1.1 (the built-in server does not).
 */
$events = function (): void {
    $chunked = isset($_GET['chunked']);
    \header('Content-Type: text/event-stream');

    if ($chunked) {
        \header('Transfer-Encoding: chunked');
    }

    foreach (["data: 1\n\n", "data: 2\n\n", "data: 3\n\n"] as $index => $event) {
        \usleep($index === 0 ? 0 : 300_000);
        echo $chunked ? \dechex(\strlen($event)) . "\r\n{$event}\r\n" : $event;
        \flush();
    }

    echo $chunked ? "0\r\n\r\n" : '';
};

$routes = [
    '/echo' => function (): void {
        \http_response_code(201);
        \header('Content-Type: application/json');
        \header('X-Agent-Name: Echo');
        \header('X-Repeated: first');
        \header('X-Repeated: second', false);
        echo \json_encode([
            'method' => $_SERVER['REQUEST_METHOD'],
            'protocol' => $_SERVER['SERVER_PROTOCOL'],
            'headers' => getallheaders(),
            'body' => \file_get_contents('php://input'),
        ]);
    },
    '/missing' => function (): void {
        \http_response_code(404);
        \header('Content-Type: text/plain');
        echo 'No agent here.';
    },
    '/redirect' => function (): void {
        \header('Location: /echo', true, 302);
    },
    '/events' => $events,
    '/slow-headers' => function (): void {
        \sleep(2);
    },
    '/slow-events' => function (): void {
        \header('Content-Type: text/event-stream');
        echo "data: 1\n\n";
        \flush();
        \sleep(2);
        echo "data: 2\n\n";
    },
];

($routes[\parse_url($_SERVER['REQUEST_URI'], \PHP_URL_PATH)] ?? $routes['/missing'])();
