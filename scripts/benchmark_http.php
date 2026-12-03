<?php

declare(strict_types=1);

/**
 * Small, dependency-free HTTP benchmark for local/staging verification.
 *
 * Safe defaults are intentionally small. Remote targets require --allow-remote.
 * This measures HTTP/backend latency, not browser rendering latency.
 */

$options = getopt('', [
    'base-url:',
    'path::',
    'requests::',
    'concurrency::',
    'label::',
    'cookie-file::',
    'header::',
    'allow-remote',
    'json',
]);

$baseUrl = rtrim((string)($options['base-url'] ?? 'http://127.0.0.1:8091'), '/');
$paths = array_values(array_filter(array_map(
    static fn(string $path): string => '/' . ltrim(trim($path), '/'),
    explode(',', (string)($options['path'] ?? '/health,/health/distributed,/metrics/distributed'))
), static fn(string $path): bool => $path !== '/'));
$requests = max(1, min(200, (int)($options['requests'] ?? 20)));
$concurrency = max(1, min(20, (int)($options['concurrency'] ?? 4)));
$label = (string)($options['label'] ?? 'http');

$host = parse_url($baseUrl, PHP_URL_HOST);
$localHosts = ['127.0.0.1', 'localhost', '::1'];
if (!is_string($host) || $host === '') {
    fwrite(STDERR, "Invalid --base-url.\n");
    exit(2);
}
if (!in_array(strtolower($host), $localHosts, true) && !array_key_exists('allow-remote', $options)) {
    fwrite(STDERR, "Remote target blocked. Add --allow-remote only for an approved low-load run.\n");
    exit(2);
}
if (!function_exists('curl_multi_init')) {
    fwrite(STDERR, "The PHP cURL extension is required.\n");
    exit(2);
}

$headers = ['Accept: application/json'];
if (isset($options['header'])) {
    $customHeaders = is_array($options['header']) ? $options['header'] : [$options['header']];
    foreach ($customHeaders as $header) {
        if (is_string($header) && trim($header) !== '') {
            $headers[] = trim($header);
        }
    }
}
$cookieFile = isset($options['cookie-file']) ? (string)$options['cookie-file'] : null;

/** @return array<string, mixed> */
function benchmarkPath(string $baseUrl, string $path, int $requests, int $concurrency, array $headers, ?string $cookieFile): array
{
    $durations = [];
    $statuses = [];
    $errors = [];
    $next = 0;
    $total = $requests;

    while ($next < $total) {
        $multi = curl_multi_init();
        /** @var array<int, array{handle: CurlHandle, started: float}> $active */
        $active = [];
        $batch = min($concurrency, $total - $next);

        for ($i = 0; $i < $batch; $i++) {
            $handle = curl_init($baseUrl . $path);
            if ($handle === false) {
                $errors[] = 'curl_init failed';
                $next++;
                continue;
            }
            curl_setopt_array($handle, [
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_FOLLOWLOCATION => false,
                CURLOPT_CONNECTTIMEOUT_MS => 5000,
                CURLOPT_TIMEOUT_MS => 30000,
                CURLOPT_HTTPHEADER => $headers,
                CURLOPT_HEADER => false,
            ]);
            if ($cookieFile !== null && $cookieFile !== '') {
                curl_setopt($handle, CURLOPT_COOKIEFILE, $cookieFile);
            }
            curl_multi_add_handle($multi, $handle);
            $active[spl_object_id($handle)] = ['handle' => $handle, 'started' => microtime(true)];
            $next++;
        }

        do {
            do {
                $running = 0;
                $result = curl_multi_exec($multi, $running);
            } while ($result === CURLM_CALL_MULTI_PERFORM);

            while ($info = curl_multi_info_read($multi)) {
                $handle = $info['handle'];
                $handleId = spl_object_id($handle);
                $meta = $active[$handleId] ?? null;
                if ($meta === null) {
                    continue;
                }
                $durationMs = (microtime(true) - $meta['started']) * 1000;
                $error = curl_error($handle);
                if ($info['result'] !== CURLE_OK || $error !== '') {
                    $errors[] = $error !== '' ? $error : curl_strerror($info['result']);
                } else {
                    $durations[] = $durationMs;
                    $statuses[] = (int)curl_getinfo($handle, CURLINFO_RESPONSE_CODE);
                }
                curl_multi_remove_handle($multi, $handle);
                curl_close($handle);
                unset($active[$handleId]);
            }

            if ($running > 0) {
                curl_multi_select($multi, 0.05);
            }
        } while ($running > 0 || $active !== []);

        curl_multi_close($multi);
    }

    sort($durations, SORT_NUMERIC);
    $count = count($durations);
    $percentile = static function (float $percent) use ($durations, $count): ?float {
        if ($count === 0) {
            return null;
        }
        $index = max(0, (int)ceil($count * $percent) - 1);
        return round((float)$durations[$index], 2);
    };

    return [
        'path' => $path,
        'requested' => $total,
        'completed' => $count,
        'failed' => count($errors),
        'status_counts' => array_count_values($statuses),
        'min_ms' => $count > 0 ? round((float)$durations[0], 2) : null,
        'p50_ms' => $percentile(0.50),
        'p95_ms' => $percentile(0.95),
        'max_ms' => $count > 0 ? round((float)$durations[$count - 1], 2) : null,
        'errors' => array_slice($errors, 0, 3),
    ];
}

$results = [];
foreach ($paths as $path) {
    $results[] = benchmarkPath($baseUrl, $path, $requests, $concurrency, $headers, $cookieFile);
}

$report = [
    'label' => $label,
    'base_url' => $baseUrl,
    'requests_per_path' => $requests,
    'concurrency' => $concurrency,
    'measured_at_utc' => gmdate('c'),
    'results' => $results,
];

if (array_key_exists('json', $options)) {
    echo json_encode($report, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT) . PHP_EOL;
    exit(0);
}

echo "Benchmark: {$label}\n";
echo "Target: {$baseUrl}\n";
echo "Requests/path: {$requests}; concurrency: {$concurrency}\n\n";
foreach ($results as $result) {
    $statusCounts = json_encode($result['status_counts'], JSON_UNESCAPED_UNICODE);
    printf(
        "%s: completed=%d failed=%d status=%s min=%sms p50=%sms p95=%sms max=%sms\n",
        $result['path'],
        $result['completed'],
        $result['failed'],
        $statusCounts,
        $result['min_ms'] ?? 'n/a',
        $result['p50_ms'] ?? 'n/a',
        $result['p95_ms'] ?? 'n/a',
        $result['max_ms'] ?? 'n/a'
    );
}
