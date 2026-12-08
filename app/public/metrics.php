<?php

declare(strict_types=1);

require __DIR__ . '/../vendor/autoload.php';

use App\Metrics;
use Prometheus\RenderTextFormat;

if (!Metrics::enabled()) {
    http_response_code(404);
    header('Content-Type: text/plain; charset=utf-8');
    echo "Метрики выключены: запустите стек мониторинга (make mon-up)\n";
    exit;
}

$renderer = new RenderTextFormat();
Metrics::initializeNoteWrites();

header('Content-Type: ' . RenderTextFormat::MIME_TYPE);
echo $renderer->render(Metrics::registry()->getMetricFamilySamples());
