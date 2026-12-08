<?php
declare(strict_types=1);

namespace App\Http;

final class RequestLog
{
    private static bool $registered = false;

    public static function register(\Monolog\Logger $logger): void
    {
        if (self::$registered) {
            return;
        }
        self::$registered = true;
        $start = hrtime(true);
        register_shutdown_function(static function () use ($logger, $start): void {
            try {
                $logger->info('http.request', [
                    'method' => $_SERVER['REQUEST_METHOD'] ?? '',
                    'uri' => parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH),
                    'status' => http_response_code() ?: 200,
                    'duration_ms' => round((hrtime(true) - $start) / 1_000_000, 2),
                ]);
            } catch (\Throwable $error) {
                error_log($error->getMessage());
            }
        });
    }
}
