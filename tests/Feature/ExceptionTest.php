<?php

use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;

class IgnoredByOwlTestException extends RuntimeException {}

it('adds reported exceptions to the request as span events', function () {
    $line = __LINE__ + 1;
    Route::get('/boom', fn () => throw new RuntimeException('Kaboom'));

    $this->get('/boom')->assertServerError();

    $roots = $this->transport->roots();
    expect($roots)->toHaveCount(1);

    $root = $roots[0];
    expect($root['status'])->toBe(['code' => 2, 'message' => RuntimeException::class])
        ->and($root['events'])->toHaveCount(1);

    $event = $root['events'][0];
    expect($event['name'])->toBe('exception')
        ->and((int) $event['timeUnixNano'])->toBeGreaterThanOrEqual((int) $root['startTimeUnixNano'])
        ->and($event['attrs']['exception.type'])->toBe(RuntimeException::class)
        ->and($event['attrs']['exception.message'])->toBe('Kaboom')
        ->and($event['attrs']['code.file.path'])->toBe(__FILE__)
        ->and($event['attrs']['code.line.number'])->toBe($line)
        ->and($event['attrs']['exception.stacktrace'])->toStartWith('#0 '.__FILE__."({$line})");

    $frames = json_decode($event['attrs']['owl.exception.frames'], true);

    expect($event['attrs']['owl.exception.handled'])->toBeFalse()
        ->and($frames)->toBeArray()->not->toBeEmpty()
        ->and(count($frames))->toBeLessThanOrEqual(50)
        ->and($frames[0])->toMatchArray(['file' => __FILE__, 'line' => $line, 'in_app' => true])
        ->and(array_keys($frames[0]))->toBe(['file', 'line', 'class', 'function', 'in_app', 'snippet'])
        ->and($frames[0]['snippet']['start_line'])->toBeLessThanOrEqual($line)
        ->and(implode("\n", $frames[0]['snippet']['lines']))->toContain("throw new RuntimeException('Kaboom')");

    $vendor = array_values(array_filter($frames, fn ($frame) => str_contains((string) $frame['file'], '/vendor/')));
    expect($vendor)->not->toBeEmpty();

    foreach ($vendor as $frame) {
        expect($frame['in_app'])->toBeFalse()
            ->and($frame)->not->toHaveKey('snippet');
    }
});

it('marks manually reported exceptions as handled', function () {
    Route::get('/handled', function () {
        report(new RuntimeException('Soft error'));

        return 'ok';
    });

    $this->get('/handled')->assertOk();

    $event = $this->transport->roots()[0]['events'][0];

    expect($event['attrs']['exception.message'])->toBe('Soft error')
        ->and($event['attrs']['owl.exception.handled'])->toBeTrue();
});

it('ships exceptions reported outside an execution as standalone traces', function () {
    report(new LogicException('Out of band'));

    $roots = $this->transport->roots();
    expect($roots)->toHaveCount(1);

    expect($roots[0]['name'])->toBe(LogicException::class)
        ->and($roots[0]['kind'])->toBe(1)
        ->and($roots[0]['attrs']['owl.execution.type'])->toBe('exception')
        ->and($roots[0]['status']['code'])->toBe(2)
        ->and($roots[0]['events'][0]['attrs']['exception.message'])->toBe('Out of band');
});

it('respects dontReport', function () {
    app(ExceptionHandler::class)->dontReport(IgnoredByOwlTestException::class);

    report(new IgnoredByOwlTestException('Ignored'));

    expect($this->transport->payloads)->toBeEmpty();
});

it('does not record the same exception twice', function () {
    $e = new RuntimeException('Once');

    report($e);
    report($e);

    expect($this->transport->roots())->toHaveCount(1);
});

it('strips bindings from query exception messages', function () {
    try {
        DB::select('select * from missing_table where email = ?', ['secret@example.com']);
    } catch (QueryException $e) {
        report($e);
    }

    $message = $this->transport->roots()[0]['events'][0]['attrs']['exception.message'];

    expect($message)->toContain('missing_table')
        ->and($message)->toContain('email = ?')
        ->and($message)->not->toContain('secret@example.com');
});

it('keeps rejected values out of the exception and its cause chain', function (bool $wrapped) {
    $value = bin2hex(random_bytes(12));
    $driver = new PDOException("Duplicate entry '$value'");
    $query = new QueryException('main', 'insert into accounts values (?)', [$value], $driver);

    report($wrapped ? new RuntimeException('Insert failed: '.$query->getMessage(), previous: $query) : $query);

    $event = $this->transport->roots()[0]['events'][0]['attrs'];

    expect($event['exception.type'])->toBe($wrapped ? RuntimeException::class : QueryException::class)
        ->and($event['exception.message'])->toContain('main', 'insert into accounts values (?)')
        ->and($event['exception.stacktrace'])->toContain('Caused by: PDOException')
        ->and(json_encode($event))->not->toContain($value);
})->with([false, true]);

it('retains the original messages of unrelated exception chains', function () {
    report(new RuntimeException('Order failed', previous: new LogicException('Payment failed')));

    $event = $this->transport->roots()[0]['events'][0]['attrs'];

    expect($event['exception.message'])->toBe('Order failed')
        ->and($event['exception.stacktrace'])->toContain('Caused by: LogicException: Payment failed');
});
