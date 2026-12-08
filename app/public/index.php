<?php
declare(strict_types=1);

use App\Http\ApiError;
use App\Http\BoardApi;
use App\Http\RequestLog;
use App\Logger;

$path = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH);
$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';

header('X-Content-Type-Options: nosniff');
header('Referrer-Policy: same-origin');
header('X-Frame-Options: DENY');

if ($path === '/notes' && getenv('ENABLE_DEMO_NOTES') === '1' && getenv('APP_ENV') === 'local') {
    require __DIR__ . '/../resources/legacy/notes.php';
    return;
}

if (is_string($path) && str_starts_with($path, '/api/')) {
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    try {
        require_once __DIR__ . '/../vendor/autoload.php';
        RequestLog::register(Logger::get());
        echo json_encode((new BoardApi())->handle($path, $method), JSON_THROW_ON_ERROR);
    } catch (ApiError $error) {
        http_response_code($error->status);
        echo json_encode(['error' => $error->getMessage()], JSON_THROW_ON_ERROR);
    } catch (Throwable $error) {
        error_log('sortix.api: ' . $error::class . ' [' . $error->getCode() . ']');
        http_response_code(500);
        echo '{"error":"Не удалось выполнить запрос. Проверьте запуск приложения и миграции."}';
    }
    return;
}

if (in_array($path, ['/', '/index.php'], true) && in_array($method, ['GET', 'HEAD'], true)) {
    header('Content-Type: text/html; charset=utf-8');
    header("Content-Security-Policy: default-src 'self'; base-uri 'none'; frame-ancestors 'none'; form-action 'self'; object-src 'none'");
    readfile(__DIR__ . '/../resources/board.html');
    return;
}
http_response_code(404);
header('Content-Type: text/plain; charset=utf-8');
echo 'Страница не найдена.';

