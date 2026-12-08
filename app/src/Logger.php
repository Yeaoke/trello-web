<?php
declare(strict_types=1);

namespace App;

use Monolog\Handler\StreamHandler;
use Monolog\Level;

final class Logger
{
    private static ?\Monolog\Logger $logger = null;

    public static function get(): \Monolog\Logger
    {
        if (self::$logger === null) {
            self::$logger = new \Monolog\Logger('sortix');
            self::$logger->pushHandler(new StreamHandler('php://stderr', Level::Info));
        }
        return self::$logger;
    }
}
