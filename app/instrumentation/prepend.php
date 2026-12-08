<?php

declare(strict_types=1);

use App\Metrics;

if (($_SERVER['SCRIPT_NAME'] ?? '') === '/metrics.php') {
    return;
}

$autoload = __DIR__ . '/../vendor/autoload.php';
if (!is_file($autoload)) {
    return;
}
require_once $autoload;

if (!Metrics::enabled()) {
    return;
}

$appRequestStart = hrtime(true);

register_shutdown_function(static function () use ($appRequestStart): void {
    $duration = (hrtime(true) - $appRequestStart) / 1e9;

    $script = (string) ($_SERVER['SCRIPT_NAME'] ?? '');
    $route = in_array($script, ['/index.php', '/health.php'], true) ? $script : 'other';

    $method = strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? ''));
    if (!in_array($method, ['GET', 'HEAD', 'POST', 'PUT', 'PATCH', 'DELETE', 'OPTIONS'], true)) {
        $method = 'OTHER';
    }

    $status = http_response_code();
    $status = $status === false ? 200 : $status;

    $error = error_get_last();
    if ($error !== null && in_array($error['type'], [E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR], true)) {
        $status = 500;
    }

    Metrics::safely(static function () use ($method, $route, $status, $duration): void {
        $registry = Metrics::registry();

        $registry
            ->getOrRegisterCounter('', 'http_requests_total', 'Количество HTTP-запросов, обработанных PHP', ['method', 'route', 'status'])
            ->inc([$method, $route, (string) $status]);

        $registry
            ->getOrRegisterHistogram(
                '',
                'http_request_duration_seconds',
                'Время обработки запроса в PHP, секунды',
                ['method', 'route'],
                [0.005, 0.01, 0.025, 0.05, 0.1, 0.25, 0.5, 0.75, 1.0, 1.5, 2.5, 5.0, 7.5, 10.0],
            )
            ->observe($duration, [$method, $route]);
    });
});
