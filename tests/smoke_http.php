<?php
declare(strict_types=1);

/**
 * End-to-end HTTP smoke tests against PHP's built-in web server using an isolated SQLite DB.
 */

/**
 * @return array{status: int, headers: array<string, string>, body: string}
 */
function http_smoke_request(string $url, string $method = 'GET', ?string $postBody = null, array $extraHeaders = []): array
{
    $headerLines = array_merge([
        'User-Agent: ScholarLocal-CI-Smoke/1.0',
    ], $extraHeaders);

    $opts = [
        'http' => [
            'method'           => $method,
            'header'           => implode("\r\n", $headerLines) . "\r\n",
            'ignore_errors'    => true,
            'follow_location'  => 0,
            'timeout'          => 10,
        ],
    ];
    if ($postBody !== null) {
        $opts['http']['content'] = $postBody;
    }

    $ctx = stream_context_create($opts);
    $body = @file_get_contents($url, false, $ctx);
    $rawHeaders = $http_response_header ?? [];

    $status = 0;
    $headers = [];
    foreach ($rawHeaders as $i => $line) {
        if ($i === 0 && preg_match('#^HTTP/\S+\s+(\d{3})#', $line, $m) === 1) {
            $status = (int) $m[1];
            continue;
        }
        $colon = strpos($line, ':');
        if ($colon !== false) {
            $key = strtolower(trim(substr($line, 0, $colon)));
            $headers[$key] = trim(substr($line, $colon + 1));
        }
    }

    return [
        'status'  => $status,
        'headers' => $headers,
        'body'    => is_string($body) ? $body : '',
    ];
}

function register_http_smoke_tests(TestSuiteRunner $runner, string $sqlitePath): void
{
    $runner->setSuite('HTTP Smoke');

    // Allocate an ephemeral free localhost port
    $sock = @stream_socket_server('tcp://127.0.0.1:0', $errno, $errstr);
    if ($sock === false) {
        $runner->test('start built-in PHP server', static function () use ($errstr): void {
            throw new AssertionFailure("Could not allocate local port: {$errstr}");
        });
        return;
    }
    $addr = stream_socket_get_name($sock, false);
    fclose($sock);
    $port = (int) substr((string) $addr, (int) strrpos((string) $addr, ':') + 1);
    $baseUrl = "http://127.0.0.1:{$port}";

    $docRoot = dirname(__DIR__);
    $cmd = [PHP_BINARY, '-S', "127.0.0.1:{$port}", '-t', $docRoot];
    $env = array_merge($_ENV, getenv(), [
        'SCHOLARLOCAL_DB_DRIVER'   => 'sqlite',
        'SCHOLARLOCAL_SQLITE_PATH' => $sqlitePath,
    ]);
    // Filter out non-string env entries just in case
    $cleanEnv = [];
    foreach ($env as $k => $v) {
        if (is_string($k) && is_string($v)) {
            $cleanEnv[$k] = $v;
        }
    }

    $descriptors = [
        0 => ['pipe', 'r'],
        1 => ['pipe', 'w'],
        2 => ['pipe', 'w'],
    ];
    $proc = proc_open($cmd, $descriptors, $pipes, $docRoot, $cleanEnv);
    if (!is_resource($proc)) {
        $runner->test('start built-in PHP server', static function (): void {
            throw new AssertionFailure('Failed to launch PHP built-in server.');
        });
        return;
    }
    fclose($pipes[0]);
    stream_set_blocking($pipes[1], false);
    stream_set_blocking($pipes[2], false);

    // Wait up to 5 seconds for server readiness
    $ready = false;
    $deadline = microtime(true) + 5.0;
    while (microtime(true) < $deadline) {
        $conn = @fsockopen('127.0.0.1', $port, $e1, $e2, 0.2);
        if (is_resource($conn)) {
            fclose($conn);
            $ready = true;
            break;
        }
        usleep(100000);
    }

    try {
        if (!$ready) {
            $stderr = stream_get_contents($pipes[2]);
            $runner->test('built-in PHP server readiness', static function () use ($stderr): void {
                throw new AssertionFailure("Built-in server did not become ready. Stderr: {$stderr}");
            });
            return;
        }

        $runner->test('GET /api/health.php returns HTTP 200 with ok=true and security headers', static function () use ($baseUrl): void {
            $res = http_smoke_request("{$baseUrl}/api/health.php");
            TestSuiteRunner::assertSame(200, $res['status'], 'Health endpoint must return HTTP 200.');
            $json = json_decode($res['body'], true);
            TestSuiteRunner::assertTrue(is_array($json) && ($json['ok'] ?? false) === true, 'Health JSON must report ok=true.');
            TestSuiteRunner::assertSame('ScholarLocal', $json['service'] ?? null);
            TestSuiteRunner::assertSame('nosniff', $res['headers']['x-content-type-options'] ?? '');
            TestSuiteRunner::assertSame('SAMEORIGIN', $res['headers']['x-frame-options'] ?? '');
            TestSuiteRunner::assertStringContains("default-src 'self'", $res['headers']['content-security-policy'] ?? '');
        });

        $runner->test('public pages render HTTP 200 without PHP errors', static function () use ($baseUrl): void {
            $pages = [
                '/index.php',
                '/browse.php',
                '/browse.php?q=TF-IDF',
                '/study.php?id=1',
                '/about.php',
                '/login.php',
                '/forgot-password.php',
                '/admin/login.php',
            ];
            foreach ($pages as $path) {
                $res = http_smoke_request($baseUrl . $path);
                TestSuiteRunner::assertSame(200, $res['status'], "Expected HTTP 200 for {$path}, got {$res['status']}.");
                TestSuiteRunner::assertStringContains('ScholarLocal', $res['body'], "Page {$path} should contain app branding.");
                foreach (['Fatal error:', 'Parse error:', 'Uncaught Error', 'Uncaught TypeError', 'Service Temporarily Unavailable'] as $errMarker) {
                    TestSuiteRunner::assertStringNotContains($errMarker, $res['body'], "Page {$path} leaked error marker: {$errMarker}");
                }
            }
        });

        $runner->test('GET /api/search.php validates short queries and returns ranked JSON results', static function () use ($baseUrl): void {
            $bad = http_smoke_request("{$baseUrl}/api/search.php?q=a");
            TestSuiteRunner::assertSame(400, $bad['status'], '1-char search query should return HTTP 400.');

            $ok = http_smoke_request("{$baseUrl}/api/search.php?q=hydroponics");
            TestSuiteRunner::assertSame(200, $ok['status'], 'Valid search query should return HTTP 200.');
            $json = json_decode($ok['body'], true);
            TestSuiteRunner::assertTrue(is_array($json) && ($json['ok'] ?? false) === true);
            TestSuiteRunner::assertGreaterThan(0, (int) ($json['count'] ?? 0), 'Search for hydroponics should return matches.');
            TestSuiteRunner::assertStringContains('Hydroponics', (string) ($json['results'][0]['title'] ?? ''));
        });

        $runner->test('protected endpoints enforce auth without leaking data', static function () use ($baseUrl): void {
            $pdfRes = http_smoke_request("{$baseUrl}/api/view-pdf.php?study_id=1");
            TestSuiteRunner::assertSame(401, $pdfRes['status'], 'Unauthenticated PDF view must return 401.');
            TestSuiteRunner::assertFalse(str_starts_with($pdfRes['body'], '%PDF-'), 'Must never leak PDF bytes to unauthenticated user.');

            $auditRes = http_smoke_request("{$baseUrl}/api/export-audit.php");
            TestSuiteRunner::assertTrue(in_array($auditRes['status'], [302, 401, 403], true), 'Unauthenticated audit export must redirect or deny.');
            TestSuiteRunner::assertFalse(str_starts_with($auditRes['body'], "PK\x03\x04"), 'Must never leak XLSX bytes to unauthenticated user.');

            $adminRes = http_smoke_request("{$baseUrl}/admin/index.php");
            TestSuiteRunner::assertSame(302, $adminRes['status'], 'Unauthenticated admin dashboard must redirect to login.');
            TestSuiteRunner::assertStringContains('login.php', $adminRes['headers']['location'] ?? '');
        });

        $runner->test('POST /login.php rejects invalid CSRF cleanly without HTTP 500', static function () use ($baseUrl): void {
            $res = http_smoke_request(
                "{$baseUrl}/login.php",
                'POST',
                http_build_query([
                    'action'     => 'login',
                    'csrf_token' => 'invalid-csrf-token',
                    'email'      => 'juan.delacruz@iskolarngbayan.pup.edu.ph',
                    'password'   => 'Student@2026!',
                ]),
                ['Content-Type: application/x-www-form-urlencoded']
            );
            TestSuiteRunner::assertTrue($res['status'] >= 200 && $res['status'] < 500, "Invalid CSRF login should not trigger 500 (got {$res['status']}).");
            TestSuiteRunner::assertStringNotContains('Service Temporarily Unavailable', $res['body']);
        });
    } finally {
        fclose($pipes[1]);
        fclose($pipes[2]);
        proc_terminate($proc);
        proc_close($proc);
    }
}
