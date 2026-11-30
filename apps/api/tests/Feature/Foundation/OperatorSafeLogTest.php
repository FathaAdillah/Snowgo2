<?php

use App\Support\Logging\OperatorSafeLog;
use Illuminate\Support\Facades\Context;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Log;
use Monolog\Level;
use Monolog\LogRecord;

it('removes free-form messages and all context from operator log records', function () {
    $record = new LogRecord(new DateTimeImmutable, 'production', Level::Error, 'password=secret', ['token' => 'secret'], ['cookie' => 'secret']);
    $safe = OperatorSafeLog::sanitize($record);
    expect($safe->message)->not->toContain('secret');
    expect($safe->context)->toBe([]);
    expect($safe->extra)->toBe([]);
    expect($safe->level)->toBe(Level::Error);
    expect($safe->channel)->toBe('operator');
    expect($record->message)->toBe('password=secret');
});

it('writes only approved diagnostics to the production stream with either operator setting', function (bool $operatorEnabled) {
    $stream = fopen('php://memory', 'w+');
    $this->beforeApplicationDestroyed(fn () => fclose($stream));
    config([
        'logging.channels.production.channels' => $operatorEnabled ? ['production_stderr', 'operator_daily'] : ['production_stderr'],
        'logging.channels.production_stderr.handler_with.stream' => $stream,
        'logging.channels.operator_daily.path' => sys_get_temp_dir().'/snowego-test-'.bin2hex(random_bytes(8)).'/operator-events.log',
    ]);
    $directory = dirname(config('logging.channels.operator_daily.path'));
    $this->beforeApplicationDestroyed(fn () => File::deleteDirectory($directory));
    $requestId = '56e976c3c1084a6b818bb4ce02e9768d';
    Context::add('request_id', $requestId);
    Context::add('session', 'private-session');
    $logger = Log::channel('production');
    $exception = new RuntimeException('sensitive@example.test', previous: new Exception('private-token'));
    $logger->error($exception->getMessage(), ['exception' => $exception, 'password' => 'private-password']);
    $logger->warning('Readiness check failed.', ['component' => 'storage', 'error' => 'private-storage-key']);
    $logger->notice('free text including a private-address');

    rewind($stream);
    $records = stream_get_contents($stream);
    expect($records)->not->toContain('sensitive@example.test', 'private-');
    [$failure, $readiness, $other] = array_map(fn ($line) => json_decode($line, true, flags: JSON_THROW_ON_ERROR), explode("\n", trim($records)));
    expect($failure['level_name'])->toBe('ERROR')
        ->and($failure['context'])->toBe(['request_id' => $requestId, 'exception' => RuntimeException::class])
        ->and($readiness['context'])->toBe(['request_id' => $requestId, 'component' => 'storage'])
        ->and($other['message'])->toBe('Application event');
})->with([false, true]);
