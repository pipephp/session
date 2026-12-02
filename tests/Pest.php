<?php

/**
 * Starts PHP's built-in server once and performs a request.
 * Returns [status, headers (lower-cased name => list of values), body].
 */
function http_get(string $case, array $cookies = [], array $server = []): array
{
    static $base = null;

    if ($base === null) {
        $port = random_int(20000, 40000);
        $cmd = [PHP_BINARY, '-d', 'output_buffering=0', '-S', "127.0.0.1:$port", __DIR__ . '/fixtures/server.php'];
        $proc = proc_open($cmd, [1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']], $pipes);
        register_shutdown_function(fn () => proc_terminate($proc));
        set_error_handler(fn () => true); // connection refused while the server boots
        for ($i = 0; $i < 50 && !fsockopen('127.0.0.1', $port); $i++) {
            usleep(100_000);
        }
        restore_error_handler();
        $base = "http://127.0.0.1:$port/";
    }

    [$responseHeaders, $body] = raw_http($base, '?' . http_build_query(['case' => $case] + $server), 'GET', $cookies === [] ? [] : ['Cookie: ' . http_build_query($cookies, '', '; ')]);

    $headers = [];
    foreach (array_slice($responseHeaders, 1) as $line) {
        [$name, $value] = array_map('trim', explode(':', $line, 2));
        $headers[strtolower($name)][] = $value;
    }

    return [(int) explode(' ', $responseHeaders[0])[1], $headers, $body];
}

/** name => value of the first Set-Cookie header for $name, with its attributes. */
function set_cookie(array $headers, string $name = 'pipesess'): ?array
{
    foreach ($headers['set-cookie'] ?? [] as $line) {
        $parts = array_map('trim', explode(';', $line));
        [$cookieName, $value] = explode('=', array_shift($parts), 2);
        if ($cookieName !== $name) {
            continue;
        }
        $attrs = [];
        foreach ($parts as $part) {
            [$k, $v] = array_pad(explode('=', $part, 2), 2, true);
            $attrs[strtolower($k)] = $v;
        }

        return ['value' => $value] + $attrs;
    }

    return null;
}

/**
 * Minimal HTTP/1.0 client over a socket (no stream wrapper, so no version-specific header variables).
 *
 * @return array{0: list<string>, 1: string} [status line + header lines, body]
 */
function raw_http(string $base, string $target, string $method = 'GET', array $headers = []): array
{
    $url = parse_url($base);
    $socket = fsockopen($url['host'], $url['port'], $errno, $errstr, 5);
    fwrite($socket, "$method /$target HTTP/1.0\r\nHost: {$url['host']}\r\n" . implode('', array_map(fn ($h) => "$h\r\n", $headers)) . "Connection: close\r\n\r\n");
    $raw = stream_get_contents($socket);
    fclose($socket);

    [$head, $body] = array_pad(explode("\r\n\r\n", $raw, 2), 2, '');

    return [explode("\r\n", $head), $body];
}
