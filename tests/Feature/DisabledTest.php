<?php

use Illuminate\Console\Events\CommandStarting;
use Illuminate\Contracts\Http\Kernel as HttpKernel;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Route;
use Pepeloper\Owl\Http\Middleware\TraceRequest;
use Pepeloper\Owl\OwlServiceProvider;
use Pepeloper\Owl\Tracer;

it('registers nothing without a token', function () {
    $this->withOwlConfig(['token' => null]);

    expect(app()->bound(Tracer::class))->toBeFalse()
        ->and(Event::hasListeners(QueryExecuted::class))->toBeFalse()
        ->and(Event::hasListeners(CommandStarting::class))->toBeFalse()
        ->and(app(HttpKernel::class)->hasMiddleware(TraceRequest::class))->toBeFalse();

    Route::get('/boom', fn () => throw new RuntimeException('Nope'));
    $this->get('/boom');

    expect($this->transport->payloads)->toBeEmpty();
});

it('registers nothing when explicitly disabled', function () {
    $this->withOwlConfig(['enabled' => false]);

    expect(app()->bound(Tracer::class))->toBeFalse()
        ->and(Event::hasListeners(QueryExecuted::class))->toBeFalse();
});

it('registers its listeners and middleware when enabled', function () {
    expect(app()->bound(Tracer::class))->toBeTrue()
        ->and(Event::hasListeners(QueryExecuted::class))->toBeTrue()
        ->and(app(HttpKernel::class)->hasMiddleware(TraceRequest::class))->toBeTrue();
});

it('decides whether it is enabled', function (array $config, string $environment, bool $expected) {
    expect(OwlServiceProvider::enabled($config, $environment))->toBe($expected);
})->with([
    'endpoint and token' => [['endpoint' => 'http://c:4318', 'token' => 't'], 'production', true],
    'no token' => [['endpoint' => 'http://c:4318', 'token' => null], 'production', false],
    'no endpoint' => [['endpoint' => '', 'token' => 't'], 'production', false],
    'testing env by default' => [['endpoint' => 'http://c:4318', 'token' => 't'], 'testing', false],
    'testing env when forced' => [['endpoint' => 'http://c:4318', 'token' => 't', 'enabled' => true], 'testing', true],
    'forced off' => [['endpoint' => 'http://c:4318', 'token' => 't', 'enabled' => 'false'], 'production', false],
    'forced on without token' => [['endpoint' => 'http://c:4318', 'token' => null, 'enabled' => true], 'production', false],
]);

it('stays off in the testing environment unless forced', function () {
    $this->withOwlConfig(['enabled' => null]);

    expect(app()->bound(Tracer::class))->toBeFalse();
});
