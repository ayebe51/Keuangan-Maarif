<?php

namespace App\Support\Logging;

use App\Domain\Organization\Services\TenantContext;
use Illuminate\Log\Logger;
use Monolog\Formatter\JsonFormatter;
use Monolog\Handler\FormattableHandlerInterface;
use Monolog\LogRecord;

class StructuredJsonTap
{
    public function __invoke(Logger $logger): void
    {
        $monolog = $logger->getLogger();

        $monolog->pushProcessor(function (LogRecord $record): LogRecord {
            $context = $record->context;

            if (! array_key_exists('correlation_id', $context)) {
                $cid = app()->bound('request') ? request()->header('X-Correlation-ID') : null;
                if ($cid !== null && $cid !== '') {
                    $context['correlation_id'] = $cid;
                }
            }

            if (! array_key_exists('organization_id', $context) && TenantContext::hasTenant()) {
                $context['organization_id'] = TenantContext::getTenantId();
            }

            if (! array_key_exists('user_id', $context) && app()->bound('auth')) {
                try {
                    $guard = auth();
                    if ($guard->hasUser()) {
                        $context['user_id'] = $guard->id();
                    }
                } catch (\Throwable) {
                    // Avoid recursive auth resolution inside log processors
                }
            }

            if (! array_key_exists('ip', $context) && app()->bound('request') && ! app()->runningInConsole()) {
                $context['ip'] = request()->ip();
            }

            $context['app_env'] = app()->environment();

            return $record->with(context: $context);
        });

        foreach ($monolog->getHandlers() as $handler) {
            if ($handler instanceof FormattableHandlerInterface) {
                $handler->setFormatter(new JsonFormatter(JsonFormatter::BATCH_MODE_JSON, true));
            }
        }
    }
}
