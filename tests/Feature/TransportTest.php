<?php

use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Route;
use Pepeloper\Owl\Transport\HttpTransport;
use Pepeloper\Owl\Transport\Transport;

it('posts JSON with the bearer token to /v1/traces', function () {
    $factory = new Factory;
    $factory->fake(['*' => $factory->response('', 200)]);

    (new HttpTransport('http://collector.test:4318', 'secret-token', http: $factory))->send('{"resourceSpans":[]}');

    $factory->assertSent(fn (Request $request) => $request->method() === 'POST'
        && $request->url() === 'http://collector.test:4318/v1/traces'
        && $request->hasHeader('Authorization', 'Bearer secret-token')
        && $request->hasHeader('Content-Type', 'application/json')
        && $request->body() === '{"resourceSpans":[]}');
});

it('posts logs to /v1/logs with the same auth', function () {
    $factory = new Factory;
    $factory->fake(['*' => $factory->response('', 200)]);

    (new HttpTransport('http://collector.test:4318/', 'secret-token', http: $factory))->send('{"resourceLogs":[]}', Transport::LOGS);

    $factory->assertSent(fn (Request $request) => $request->method() === 'POST'
        && $request->url() === 'http://collector.test:4318/v1/logs'
        && $request->hasHeader('Authorization', 'Bearer secret-token')
        && $request->body() === '{"resourceLogs":[]}');
});

it('never throws and backs off after a failure', function () {
    $factory = new Factory;
    $factory->fake(['*' => $factory->failedConnection()]);

    $transport = new HttpTransport('http://collector.test:4318', 'secret-token', http: $factory);

    $transport->send('{}');
    $transport->send('{}');

    $factory->assertSentCount(1);
});

it('uses the configured endpoint by default', function () {
    $this->withOwlConfig(['endpoint' => 'https://otel.example.com/']);

    // Drop the fake bound by the test case to get the real binding.
    app()->forgetInstance(Transport::class);
    $transport = app(Transport::class);

    expect($transport)->toBeInstanceOf(HttpTransport::class)
        ->and($transport->url())->toBe('https://otel.example.com/v1/traces')
        ->and($transport->url(Transport::LOGS))->toBe('https://otel.example.com/v1/logs');
});

it('does not touch the host app Http fake or its stray request guard', function () {
    // Use the real transport against a port nothing listens on.
    app()->instance(Transport::class, new HttpTransport('http://127.0.0.1:9', 'secret-token', 1, 1));

    Http::fake();
    Http::preventStrayRequests();

    Route::get('/ok', fn () => 'ok');

    $this->get('/ok')->assertOk();

    Http::assertNothingSent();
});

it('keeps sending valid telemetry after a payload rejection', function () {
    $factory = new Factory;
    $factory->fake(['*' => $factory->sequence()->pushStatus(413)->pushStatus(200)->pushStatus(200)]);
    $transport = new HttpTransport('http://collector.test', 'fake', http: $factory);

    $transport->send('{}', Transport::LOGS);
    $transport->send('{}', Transport::TRACES);
    $transport->send('{}', Transport::LOGS);

    $factory->assertSentCount(3);
});

it('backs off only the failed signal when the collector is unavailable', function () {
    $factory = new Factory;
    $factory->fake([
        '*/v1/logs' => $factory->failedConnection(),
        '*/v1/traces' => $factory->response('', 200),
    ]);
    $transport = new HttpTransport('http://collector.test', 'fake', http: $factory);

    $transport->send('{}', Transport::LOGS);
    $transport->send('{}', Transport::LOGS);
    $transport->send('{}', Transport::TRACES);

    $factory->assertSentCount(2);
    $factory->assertSent(fn (Request $request) => $request->url() === 'http://collector.test/v1/traces');
});
