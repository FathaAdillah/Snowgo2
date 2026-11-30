<?php

namespace App\Support\Logging;

use Illuminate\Support\Facades\Context;
use Monolog\LogRecord;
use Monolog\Processor\ProcessorInterface;
use Throwable;

final class ProductionLog implements ProcessorInterface
{
    public function __invoke(LogRecord $record): LogRecord
    {
        $context = [];
        $requestId = Context::get('request_id');
        if (is_string($requestId) && preg_match('/\A(?:[a-f0-9]{32}|[a-f0-9]{8}(?:-[a-f0-9]{4}){3}-[a-f0-9]{12})\z/i', $requestId) === 1) {
            $context['request_id'] = $requestId;
        }

        $message = 'Application event';
        $exception = $record->context['exception'] ?? null;
        if ($exception instanceof Throwable) {
            $message = 'Application exception';
            $context['exception'] = str_contains($exception::class, '@anonymous') ? get_parent_class($exception) : $exception::class;
        } elseif ($record->message === 'Readiness check failed.') {
            $message = 'Readiness check failed.';
            $component = $record->context['component'] ?? null;
            if (in_array($component, ['database', 'redis', 'storage'], true)) {
                $context['component'] = $component;
            }
        } elseif ($record->message === 'Notification email queue dispatch failed') {
            $message = 'Notification email queue dispatch failed';
            $deliveryId = $record->context['delivery_id'] ?? null;
            if (is_int($deliveryId)) {
                $context['delivery_id'] = $deliveryId;
            }
        } elseif ($record->message === 'Courier API unavailable; checking manual rate.') {
            $message = 'Courier API unavailable; checking manual rate.';
        }

        return $record->with(channel: 'production', message: $message, context: $context, extra: []);
    }
}
