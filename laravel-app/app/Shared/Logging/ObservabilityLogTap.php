<?php

namespace App\Shared\Logging;

use Illuminate\Log\Logger;
use Monolog\Handler\FormattableHandlerInterface;

final class ObservabilityLogTap
{
    public function __invoke(Logger $logger): void
    {
        $formatter = new ObservabilityJsonFormatter();

        foreach ($logger->getHandlers() as $handler) {
            if ($handler instanceof FormattableHandlerInterface) {
                $handler->setFormatter($formatter);
            }
        }
    }
}
