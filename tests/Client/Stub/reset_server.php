<?php

declare(strict_types=1);

/**
 * Server that StreamTransportTest starts on the address given as argument, to cut answers with a connection reset,
 * which the PHP built-in server cannot do: closing a connection whose request was never read makes the system
 * send a reset instead of a normal end. /events sends the head of an event stream and one event; /refused, a whole
 * 401 answer, as an agent refusing a request without reading it; any other path, the start of a JSON answer.
 */

$server = \stream_socket_server("tcp://{$_SERVER['argv'][1]}");

while ($connection = \stream_socket_accept($server, -1)) {
    $request = (string) \stream_socket_recvfrom($connection, 1024, \STREAM_PEEK);
    \fwrite($connection, match (true) {
        \str_starts_with($request, 'GET /events ') => "HTTP/1.1 200 OK\r\nContent-Type: text/event-stream\r\n\r\ndata: 1\n\n",
        \str_starts_with($request, 'POST /refused ') => "HTTP/1.1 401 Unauthorized\r\nContent-Type: application/json\r\nContent-Length: 30\r\n\r\n{\"message\":\"Unauthenticated.\"}",
        default => "HTTP/1.1 200 OK\r\nContent-Type: application/json\r\nContent-Length: 64\r\n\r\n{\"jsonrpc\":\"2.0\",",
    });
    \usleep(200_000);
    \fclose($connection);
}
