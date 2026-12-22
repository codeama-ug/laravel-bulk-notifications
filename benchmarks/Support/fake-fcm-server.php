<?php

use Codeama\BulkNotifications\Benchmarks\Support\FakeFcmServer;

/**
 * Minimal stand-in for the Google APIs the FCM benchmark talks to, so it never reaches Google.
 *
 * Usage: php fake-fcm-server.php <latency in ms>
 *
 * Listens on a free port on 127.0.0.1 and prints it as the first line on stdout. Handles any number of
 * concurrent keep-alive HTTP/1.1 connections and answers every request after the given latency, like a remote
 * API would:
 *
 * - POST .../token                 → an OAuth access token (for the service account auth of the SDK)
 * - POST .../messages:send         → a successful FCM v1 send response
 * - anything else                  → 404
 *
 * Started and stopped by {@see FakeFcmServer}.
 */
$latency = max(0, (int) ($argv[1] ?? 0)) / 1000;

$server = stream_socket_server('tcp://127.0.0.1:0', $errorCode, $errorMessage);

if ($server === false) {
    fwrite(STDERR, "Cannot listen: $errorMessage\n");
    exit(1);
}

stream_set_blocking($server, false);
fwrite(STDOUT, explode(':', stream_socket_get_name($server, false))[1]."\n");
fflush(STDOUT);

/** @var array<int, resource> $clients */
$clients = [];
/** @var array<int, string> $readBuffers */
$readBuffers = [];
/** @var array<int, string> $writeBuffers */
$writeBuffers = [];
/** @var array<int, true> $continued connections already told to send the body of an "Expect: 100-continue" request */
$continued = [];
/** @var list<array{at: float, id: int, response: string}> $scheduled responses waiting for the latency to pass */
$scheduled = [];
$messageNumber = 0;

$respond = function (string $requestLine) use (&$messageNumber): string {
    [, $path] = explode(' ', $requestLine) + [1 => ''];

    [$status, $body] = match (true) {
        str_ends_with($path, '/token') => ['200 OK', json_encode([
            'access_token' => 'fake-access-token',
            'expires_in' => 3600,
            'token_type' => 'Bearer',
        ])],
        str_ends_with($path, '/messages:send') => ['200 OK', json_encode([
            'name' => 'projects/bench/messages/'.++$messageNumber,
        ])],
        default => ['404 Not Found', json_encode(['error' => ['code' => 404, 'message' => 'Not found']])],
    };

    return "HTTP/1.1 $status\r\nContent-Type: application/json\r\nContent-Length: ".strlen($body)
        ."\r\nConnection: keep-alive\r\n\r\n$body";
};

while (true) {
    $read = [$server, ...array_values($clients)];
    $write = array_values(array_intersect_key($clients, array_filter($writeBuffers, strlen(...))));
    $except = null;

    $timeout = $scheduled === [] ? 1.0 : max(0, min(array_column($scheduled, 'at')) - microtime(true));

    if (stream_select($read, $write, $except, (int) $timeout, (int) (fmod($timeout, 1) * 1_000_000)) === false) {
        break;
    }

    foreach ($read as $socket) {
        if ($socket === $server) {
            while ($client = @stream_socket_accept($server, 0)) {
                stream_set_blocking($client, false);
                $id = (int) $client;
                $clients[$id] = $client;
                $readBuffers[$id] = '';
                $writeBuffers[$id] = '';
            }

            continue;
        }

        $id = (int) $socket;
        $data = fread($socket, 65536);

        if ($data === '' || $data === false) {
            if (feof($socket)) {
                fclose($socket);
                unset($clients[$id], $readBuffers[$id], $writeBuffers[$id], $continued[$id]);
            }

            continue;
        }

        $readBuffers[$id] .= $data;

        // take every complete request off the buffer
        while (($headerEnd = strpos($readBuffers[$id], "\r\n\r\n")) !== false) {
            $head = substr($readBuffers[$id], 0, $headerEnd);
            $length = preg_match('/^content-length:\s*(\d+)/im', $head, $match) ? (int) $match[1] : 0;

            if (strlen($readBuffers[$id]) < $headerEnd + 4 + $length) {
                if (! isset($continued[$id]) && preg_match('/^expect:\s*100-continue/im', $head)) {
                    $writeBuffers[$id] .= "HTTP/1.1 100 Continue\r\n\r\n";
                    $continued[$id] = true;
                }

                break;
            }

            $readBuffers[$id] = substr($readBuffers[$id], $headerEnd + 4 + $length);
            unset($continued[$id]);
            $scheduled[] = [
                'at' => microtime(true) + $latency,
                'id' => $id,
                'response' => $respond(strtok($head, "\r\n")),
            ];
        }
    }

    foreach ($write as $socket) {
        $id = (int) $socket;
        $written = @fwrite($socket, $writeBuffers[$id]);
        $writeBuffers[$id] = $written === false ? '' : substr($writeBuffers[$id], $written);
    }

    // release the responses whose latency has passed
    $now = microtime(true);

    foreach ($scheduled as $index => $response) {
        if ($response['at'] <= $now) {
            if (isset($writeBuffers[$response['id']])) {
                $writeBuffers[$response['id']] .= $response['response'];
            }

            unset($scheduled[$index]);
        }
    }
}
