<?php

namespace App\Logging;

use Illuminate\Log\Logger as IlluminateLogger;
use Monolog\Handler\FilterHandler;
use Monolog\Handler\RotatingFileHandler;
use Monolog\Logger as MonologLogger;

class SplitDailyLogs
{
    /**
     * Customize the Monolog logger for the "split_daily" channel.
     *
     * - laravel-YYYY-MM-DD.log: DEBUG..WARNING
     * - laravel-error-YYYY-MM-DD.log: ERROR..
     */
    public function __invoke(IlluminateLogger|MonologLogger $logger, string $channel = ''): void
    {
        $monolog = $logger instanceof IlluminateLogger ? $logger->getLogger() : $logger;
        $channel = $channel !== '' ? $channel : 'split_daily';

        $existingHandlers = $monolog->getHandlers();
        $formatter = null;

        if (isset($existingHandlers[0]) && method_exists($existingHandlers[0], 'getFormatter')) {
            $formatter = $existingHandlers[0]->getFormatter();
        }

        $days = (int) (config("logging.channels.$channel.days") ?? 14);

        $nonErrorLogPath = config("logging.channels.$channel.path") ?? storage_path('logs/laravel.log');
        $errorLogPath = storage_path('logs/laravel-error.log');

        $nonErrorRotating = new RotatingFileHandler($nonErrorLogPath, $days, MonologLogger::DEBUG, true);
        $errorRotating = new RotatingFileHandler($errorLogPath, $days, MonologLogger::ERROR, true);

        if ($formatter && method_exists($nonErrorRotating, 'setFormatter')) {
            $nonErrorRotating->setFormatter($formatter);
            $errorRotating->setFormatter($formatter);
        }

        $nonErrorFiltered = new FilterHandler($nonErrorRotating, MonologLogger::DEBUG, MonologLogger::WARNING, true);

        $monolog->setHandlers([
            $nonErrorFiltered,
            $errorRotating,
        ]);
    }
}
