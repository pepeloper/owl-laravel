<?php

use Illuminate\Database\QueryException;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Route;
use Pepeloper\Owl\Owl;
use Pepeloper\Owl\Recorders\LogRecorder;
use Pepeloper\Owl\Testing\FakeTransport;
use Pepeloper\Owl\Tests\Fixtures\FailingJob;
use Pepeloper\Owl\Tests\Fixtures\LoggingJob;
use Pepeloper\Owl\Tracer;
use Pepeloper\Owl\Transport\Transport;

it('ships log records as OTLP/HTTP JSON', function () {
    Route::get('/log', function () {
        Log::info('Order placed', ['order' => 42]);

        return 'ok';
    });

    $this->get('/log')->assertOk();

    expect($this->transport->logPayloads)->toHaveCount(1);

    $payload = $this->transport->logPayloads[0];
    expect($payload)->toHaveKeys(['resourceLogs.0.resource.attributes', 'resourceLogs.0.scopeLogs.0.logRecords'])
        ->and($payload['resourceLogs'][0]['scopeLogs'][0]['scope'])->toBe(['name' => Owl::NAME, 'version' => Owl::VERSION])
        ->and($payload['resourceLogs'][0]['resource'])->toBe($this->transport->payloads[0]['resourceSpans'][0]['resource']);

    $resource = FakeTransport::decode($payload['resourceLogs'][0]['resource']['attributes']);
    expect($resource)->toMatchArray([
        'service.name' => 'laravel',
        'deployment.environment.name' => 'testing',
        'host.name' => gethostname(),
        'telemetry.sdk.name' => 'owl-laravel',
    ]);

    $record = $payload['resourceLogs'][0]['scopeLogs'][0]['logRecords'][0];
    expect($record['timeUnixNano'])->toBeString()->toMatch('/^\d{19}$/')
        ->and(abs((int) $record['timeUnixNano'] - (int) (microtime(true) * 1e9)))->toBeLessThan(5_000_000_000)
        ->and($record['severityNumber'])->toBe(9)
        ->and($record['severityText'])->toBe('INFO')
        ->and($record['body'])->toBe(['stringValue' => 'Order placed'])
        ->and($record['traceId'])->toMatch('/^[0-9a-f]{32}$/')
        ->and($record['spanId'])->toMatch('/^[0-9a-f]{16}$/')
        ->and($record['attributes'])->toBe([
            ['key' => 'owl.log.context', 'value' => ['stringValue' => '{"order":42}']],
        ]);
});

it('links records to the request root span', function () {
    Route::get('/log', function () {
        Log::info('First');
        Log::warning('Second');

        return 'ok';
    });

    $this->get('/log')->assertOk();

    $root = $this->transport->roots()[0];
    $logs = $this->transport->logs();

    expect($logs)->toHaveCount(2)
        ->and(array_column($logs, 'traceId'))->each->toBe($root['traceId'])
        ->and(array_column($logs, 'spanId'))->each->toBe($root['spanId']);
});

it('links records to the job root span', function () {
    config(['queue.default' => 'database']);

    LoggingJob::dispatch();

    Artisan::call('queue:work', ['--once' => true]);

    $root = $this->transport->roots()[0];
    $logs = $this->transport->logs();

    expect($root['attrs']['owl.execution.type'])->toBe('job')
        ->and($logs)->toHaveCount(1)
        ->and($logs[0]['body']['stringValue'])->toBe('Sending invoices')
        ->and($logs[0]['traceId'])->toBe($root['traceId'])
        ->and($logs[0]['spanId'])->toBe($root['spanId']);
});

it('links the report of a failed job to the job, even after it ended', function () {
    config(['queue.default' => 'database']);

    FailingJob::dispatch();

    Artisan::call('queue:work', ['--once' => true]);
    $this->app->terminate();

    $root = $this->transport->roots()[0];
    $logs = $this->transport->logs();

    expect($logs)->toHaveCount(1)
        ->and($logs[0]['severityText'])->toBe('ERROR')
        ->and($logs[0]['attrs']['exception.message'])->toBe('The job broke')
        ->and($logs[0]['traceId'])->toBe($root['traceId'])
        ->and($logs[0]['spanId'])->toBe($root['spanId']);
});

it('links records to the command root span and ships them when it ends', function () {
    Artisan::command('owl:log', function () {
        Log::info('Importing');
    });

    Artisan::call('owl:log');

    $root = $this->transport->roots()[0];
    $logs = $this->transport->logs();

    expect($root['attrs']['owl.execution.type'])->toBe('command')
        ->and($logs)->toHaveCount(1)
        ->and($logs[0]['traceId'])->toBe($root['traceId'])
        ->and($logs[0]['spanId'])->toBe($root['spanId']);
});

it('ships records outside an execution with empty ids', function () {
    Log::notice('Booting');

    expect($this->transport->logPayloads)->toBeEmpty();

    $this->app->terminate();

    $logs = $this->transport->logs();

    expect($logs)->toHaveCount(1)
        ->and($logs[0]['traceId'])->toBe('')
        ->and($logs[0]['spanId'])->toBe('')
        ->and($logs[0]['severityText'])->toBe('NOTICE')
        ->and($logs[0]['attrs'])->toBe([]);
});

it('maps Laravel levels to OpenTelemetry severities', function (string $level, int $number) {
    Log::log($level, 'Message');
    $this->app->terminate();

    expect($this->transport->logs()[0])->toMatchArray([
        'severityText' => strtoupper($level),
        'severityNumber' => $number,
    ]);
})->with([
    ['debug', 5],
    ['info', 9],
    ['notice', 10],
    ['warning', 13],
    ['error', 17],
    ['critical', 18],
    ['alert', 19],
    ['emergency', 21],
]);

it('skips records below the configured level', function () {
    $this->withOwlConfig(['logs' => ['level' => 'warning']]);

    Log::debug('Debug');
    Log::info('Info');
    Log::warning('Warning');
    Log::error('Error');
    $this->app->terminate();

    expect(array_column(array_column($this->transport->logs(), 'body'), 'stringValue'))->toBe(['Warning', 'Error']);
});

it('sends the context without the exception, and the exception attributes', function () {
    Route::get('/fail', function () {
        Log::error('Payment failed', [
            'exception' => new RuntimeException('Card declined'),
            'order' => 42,
            'tags' => ['a', 'b'],
        ]);

        return 'ok';
    });

    $this->get('/fail')->assertOk();

    $log = $this->transport->logs()[0];

    expect($log['body']['stringValue'])->toBe('Payment failed')
        ->and($log['attrs'])->toBe([
            'owl.log.context' => '{"order":42,"tags":["a","b"]}',
            'exception.type' => RuntimeException::class,
            'exception.message' => 'Card declined',
        ]);
});

it('records exception reports inside the request that reported them', function () {
    Route::get('/boom', fn () => throw new RuntimeException('Kaboom'));

    $this->get('/boom')->assertServerError();

    $root = $this->transport->roots()[0];
    $log = $this->transport->logs()[0];

    expect($log['severityText'])->toBe('ERROR')
        ->and($log['body']['stringValue'])->toBe('Kaboom')
        ->and($log['attrs']['exception.type'])->toBe(RuntimeException::class)
        ->and($log['traceId'])->toBe($root['traceId'])
        ->and($log['spanId'])->toBe($root['spanId']);
});

it('strips bindings from reported query exceptions', function () {
    try {
        DB::select('select * from missing_table where email = ?', ['secret@example.com']);
    } catch (QueryException $e) {
        report($e);
    }

    $this->app->terminate();

    $log = $this->transport->logs()[0];

    expect($log['body']['stringValue'])->toContain('email = ?')->not->toContain('secret@example.com')
        ->and($log['attrs']['exception.message'])->toBe($log['body']['stringValue'])
        ->and($log['attrs']['owl.log.context'] ?? '')->not->toContain('secret@example.com');
});

it('cuts the body to 8 KB without splitting characters', function () {
    Log::info(str_repeat('a', 8_191).'ñ'.str_repeat('b', 100));
    $this->app->terminate();

    $body = $this->transport->logs()[0]['body']['stringValue'];

    expect(strlen($body))->toBe(8_191)
        ->and(mb_check_encoding($body, 'UTF-8'))->toBeTrue();
});

it('drops context keys that do not fit in 8 KB, keeping valid JSON', function () {
    Log::info('Big context', [
        'first' => str_repeat('a', 3_000),
        'second' => str_repeat('b', 3_000),
        'third' => str_repeat('c', 3_000),
        'small' => 1,
    ]);
    $this->app->terminate();

    $context = $this->transport->logs()[0]['attrs']['owl.log.context'];

    expect(strlen($context))->toBeLessThanOrEqual(8_192)
        ->and(json_decode($context, true, flags: JSON_THROW_ON_ERROR))->toBe([
            'first' => str_repeat('a', 3_000),
            'second' => str_repeat('b', 3_000),
            'small' => 1,
        ]);
});

it('caps records per execution and counts the dropped ones', function () {
    $this->withOwlConfig(['logs' => ['max_records' => 3]]);

    Route::get('/chatty', function () {
        foreach (range(1, 5) as $i) {
            Log::info("Line {$i}");
        }

        return 'ok';
    });

    $this->get('/chatty')->assertOk();

    expect($this->transport->logs())->toHaveCount(3)
        ->and($this->transport->roots()[0]['attrs']['owl.logs.dropped'])->toBe(2);
});

it('records nothing when logs are disabled', function () {
    $this->withOwlConfig(['logs' => ['enabled' => false]]);

    Route::get('/log', function () {
        Log::error('Ignored');

        return 'ok';
    });

    $this->get('/log')->assertOk();
    $this->app->terminate();

    $listeners = Event::getRawListeners()[MessageLogged::class] ?? [];

    expect(collect($listeners)->contains(fn ($listener) => $listener instanceof LogRecorder))->toBeFalse()
        ->and($this->transport->payloads)->toHaveCount(1)
        ->and($this->transport->logPayloads)->toBeEmpty();
});

it('does not record logs written while Owl is sending', function () {
    $fake = $this->transport;

    app()->instance(Transport::class, new class($fake) implements Transport
    {
        public function __construct(private FakeTransport $fake) {}

        public function send(string $json, string $signal = self::TRACES): void
        {
            Log::warning("[owl] Could not ship {$signal}");

            $this->fake->send($json, $signal);
        }
    });

    Route::get('/log', function () {
        Log::info('From the app');

        return 'ok';
    });

    $this->get('/log')->assertOk();
    $this->app->terminate();

    expect(array_column(array_column($this->transport->logs(), 'body'), 'stringValue'))->toBe(['From the app']);
});

it('sanitizes the driver error in automatic database logs', function (bool $wrapped) {
    $value = bin2hex(random_bytes(12));
    $driver = new PDOException("Duplicate entry '$value'");
    $query = new QueryException('main', 'insert into accounts values (?)', [$value], $driver);

    report($wrapped ? new RuntimeException('Insert failed: '.$query->getMessage(), previous: $query) : $query);
    $this->app->terminate();

    $log = $this->transport->logs()[0];

    expect($log['body']['stringValue'])->toContain('main', 'insert into accounts values (?)')
        ->and($log['attrs']['exception.message'])->toBe($log['body']['stringValue'])
        ->and(json_encode($log))->not->toContain($value);
})->with([false, true]);

it('splits large log batches at record boundaries without changing order or trace links', function () {
    $transport = new class($this->transport) implements Transport
    {
        public array $sizes = [];

        public function __construct(private FakeTransport $fake) {}

        public function send(string $json, string $signal = self::TRACES): void
        {
            if ($signal === self::LOGS) {
                $this->sizes[] = strlen($json);
            }

            $this->fake->send($json, $signal);
        }
    };
    app()->instance(Transport::class, $transport);

    Route::get('/large-batch', function () {
        $exception = new RuntimeException(str_repeat('x', 4000));
        $context = str_repeat('ñ', 4025);
        $body = str_repeat('a', 8096)."\nΩ";
        foreach (range(1, 1000) as $i) {
            Event::dispatch(new MessageLogged('info', "$i:$body", ['detail' => $context, 'exception' => $exception]));
        }

        return 'ok';
    });

    $this->get('/large-batch')->assertOk();
    $this->app->terminate();

    expect($transport->sizes)->toHaveCount(2)
        ->and(max($transport->sizes))->toBeLessThanOrEqual(16 * 1024 * 1024);

    $root = $this->transport->roots()[0];
    $logs = $this->transport->logs();
    $ids = array_map(fn ($record) => (int) $record['body']['stringValue'], $logs);

    expect($ids)->toBe(range(1, 1000))
        ->and(array_unique(array_column($logs, 'traceId')))->toBe([$root['traceId']])
        ->and(array_unique(array_column($logs, 'spanId')))->toBe([$root['spanId']])
        ->and($logs[999]['body']['stringValue'])->toEndWith("\nΩ");
});

it('counts and skips an oversized record without losing neighbouring logs', function () {
    Route::get('/too-large', function () {
        Log::info('First');
        $tracer = app(Tracer::class);
        $tracer->recordLog(['body' => ['stringValue' => str_repeat('x', 16 * 1024 * 1024)]], $tracer->current());
        Log::info('Last');

        return 'ok';
    });

    $this->get('/too-large')->assertOk();
    app(Tracer::class)->flushLogs();

    expect($this->transport->roots()[0]['attrs']['owl.logs.dropped'] ?? null)->toBe(1)
        ->and($this->transport->logPayloads)->toHaveCount(1)
        ->and(array_column(array_column($this->transport->logs(), 'body'), 'stringValue'))->toBe(['First', 'Last']);
});

it('still flushes 1000 small records and ignores an empty flush', function () {
    for ($i = 0; $i < 999; $i++) {
        Event::dispatch(new MessageLogged('info', 'Small', []));
    }

    expect($this->transport->logPayloads)->toBeEmpty();

    Event::dispatch(new MessageLogged('info', 'Last', []));
    expect($this->transport->logPayloads)->toHaveCount(1);

    app(Tracer::class)->flushLogs();
    expect($this->transport->logPayloads)->toHaveCount(1)
        ->and($this->transport->logs())->toHaveCount(1000);
});

it('isolates an unencodable log without throwing into the host', function () {
    Route::get('/invalid-log', function () {
        $tracer = app(Tracer::class);
        $tracer->recordLog(['attributes' => [INF]], $tracer->current());
        Log::info('Still here');

        return 'ok';
    });

    $this->get('/invalid-log')->assertOk();

    expect($this->transport->roots()[0]['attrs']['owl.logs.dropped'])->toBe(1)
        ->and($this->transport->logs())->toHaveCount(1)
        ->and($this->transport->logs()[0]['body']['stringValue'])->toBe('Still here');
});
