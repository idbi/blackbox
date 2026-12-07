<?php

// Cost of TraceRequest with tracing off, on without an SDK, and on with a real OTLP exporter.
// Run: php bench/tracing.php            (all modes, comparison table)
//      php bench/tracing.php <mode>     (one mode, JSON lines)
// Modes: off | noop | sdk-batch | sdk-flush
// Real export needs OTLP_ENDPOINT (see bench/docker).

require __DIR__.'/../vendor/autoload.php';

ini_set('memory_limit', '2G');

use Blackbox\Http\Middleware\TraceRequest;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

require __DIR__.'/bootstrap.php';

const MODES = BENCH_MODES;

if (! isset($argv[1])) {
    $rows = [];
    foreach (MODES as $mode) {
        fwrite(STDERR, "== $mode\n");
        exec(escapeshellarg(PHP_BINARY).' '.escapeshellarg(__FILE__).' '.$mode.' 2>&1', $out, $code);
        if ($code !== 0) {
            fwrite(STDERR, implode("\n", $out)."\n");
            fwrite(STDERR, "mode $mode failed\n");
            exit(1);
        }
    }
    foreach ($out as $line) {
        if ($line !== '' && $line[0] === '{') {
            $r = json_decode($line, true);
            $rows[$r['case']][$r['mode']] = $r;
        }
    }
    foreach ($rows as $case => $byMode) {
        if (array_diff(MODES, array_keys($byMode)) !== []) {
            fwrite(STDERR, "missing modes for $case\n");
            exit(1);
        }
    }
    printf("PHP %s | opcache %s\n\n", PHP_VERSION, function_exists('opcache_get_status') && @opcache_get_status(false) ? 'on' : 'off');
    printf("%-22s %-10s %10s %10s %10s %12s %12s\n", 'case', 'mode', 'p50 µs', 'p95 µs', 'mean µs', 'Δ p50 vs off', 'flush µs');
    foreach ($rows as $case => $byMode) {
        foreach (MODES as $mode) {
            $r = $byMode[$mode];
            printf("%-22s %-10s %10.1f %10.1f %10.1f %12s %12s\n", $case, $mode, $r['p50'], $r['p95'], $r['mean'],
                $mode === 'off' ? '-' : sprintf('%+.1f', $r['p50'] - $byMode['off']['p50']),
                $r['flush'] === null ? '-' : sprintf('%.0f', $r['flush']));
        }
        echo "\n";
    }
    exit(0);
}

$mode = $argv[1];
[$app, $provider, $path] = bench_boot($mode);

$connection = $app['db']->connection();
$events = $app['events'];
$middleware = $app->make(TraceRequest::class);
$response = new Response('{"ok":true}', 200, ['Content-Type' => 'application/json']);
$headers = ['CONTENT_TYPE' => 'application/json', 'HTTP_AUTHORIZATION' => 'Bearer '.str_repeat('x', 40), 'HTTP_X_SESSION_ID' => 'sess-1'];

$cases = [
    'GET, 0 queries' => [0, fn () => Request::create('/api/orders?page=2', 'GET', [], [], [], $headers)],
    'GET, 10 queries' => [10, fn () => Request::create('/api/orders?page=2', 'GET', [], [], [], $headers)],
    'POST, 40 queries' => [40, fn () => Request::create('/api/orders', 'POST', [], [], [], $headers, json_encode(['customer_id' => 77, 'items' => range(1, 20)]))],
];

$iterations = $mode === 'sdk-flush' ? 300 : 1500;

foreach ($cases as $name => [$queries, $make]) {
    $next = function () use ($queries, $events, $connection, $response) {
        for ($i = 0; $i < $queries; $i++) {
            $events->dispatch(new QueryExecuted('select * from orders where store_id = ? and status = ?', [1, 'open'], 1.2, $connection));
        }

        return $response;
    };

    // Warm up (opcache/JIT, class loading), then time each request on its own.
    for ($i = 0; $i < 50; $i++) {
        $r = $make();
        $middleware->handle($r, $next);
        $middleware->terminate($r, $response);
    }
    $provider?->forceFlush();

    $times = [];
    $flushes = [];
    for ($i = 0; $i < $iterations; $i++) {
        $r = $make();
        $start = hrtime(true);
        $middleware->handle($r, $next);
        $times[] = (hrtime(true) - $start) / 1000;
        $middleware->terminate($r, $response);

        if ($mode === 'sdk-flush') {
            $start = hrtime(true);
            $provider->forceFlush();
            $flushes[] = (hrtime(true) - $start) / 1000;
        }
    }
    $provider?->forceFlush();

    sort($times);
    sort($flushes);
    echo json_encode([
        'case' => $name, 'mode' => $mode,
        'p50' => $times[intdiv(count($times), 2)],
        'p95' => $times[(int) (count($times) * 0.95)],
        'mean' => array_sum($times) / count($times),
        'flush' => $flushes ? $flushes[intdiv(count($flushes), 2)] : null,
    ])."\n";
}

$provider?->shutdown();
@unlink($path);
