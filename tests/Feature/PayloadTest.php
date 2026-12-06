<?php

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Pepeloper\Owl\Otlp\Encoder;
use Pepeloper\Owl\Owl;

it('ships valid OTLP/HTTP JSON', function () {
    Route::get('/shape', function () {
        DB::select('select 1');

        return 'ok';
    });

    $this->get('/shape')->assertOk();

    $payload = $this->transport->payloads[0];

    expect($payload)->toHaveKeys(['resourceSpans.0.resource.attributes', 'resourceSpans.0.scopeSpans.0.spans'])
        ->and($payload['resourceSpans'][0]['scopeSpans'][0]['scope'])->toBe(['name' => Owl::NAME, 'version' => Owl::VERSION]);

    $resource = $this->transport::decode($payload['resourceSpans'][0]['resource']['attributes']);
    expect($resource)->toMatchArray([
        'service.name' => 'laravel',
        'deployment.environment.name' => 'testing',
        'host.name' => gethostname(),
        'telemetry.sdk.name' => 'owl-laravel',
        'telemetry.sdk.language' => 'php',
    ])->and($resource)->not->toHaveKey('service.version');

    $spans = $payload['resourceSpans'][0]['scopeSpans'][0]['spans'];
    expect($spans)->toHaveCount(2);

    foreach ($spans as $span) {
        expect($span['traceId'])->toMatch('/^[0-9a-f]{32}$/')
            ->and($span['spanId'])->toMatch('/^[0-9a-f]{16}$/')
            ->and($span['kind'])->toBeInt()
            ->and($span['startTimeUnixNano'])->toBeString()->toMatch('/^\d{19}$/')
            ->and($span['endTimeUnixNano'])->toBeString()->toMatch('/^\d{19}$/')
            ->and((int) $span['endTimeUnixNano'])->toBeGreaterThanOrEqual((int) $span['startTimeUnixNano'])
            ->and($span['status']['code'])->toBeInt();

        foreach ($span['attributes'] as $attribute) {
            expect($attribute)->toHaveKeys(['key', 'value'])
                ->and(array_keys($attribute['value']))->toHaveCount(1);
        }
    }

    expect($spans[0])->not->toHaveKey('parentSpanId')
        ->and($spans[1]['parentSpanId'])->toMatch('/^[0-9a-f]{16}$/')
        ->and($spans[1]['parentSpanId'])->toBe($spans[0]['spanId'])
        ->and($spans[1]['traceId'])->toBe($spans[0]['traceId']);

    // Timestamps are close to "now", in nanoseconds.
    expect(abs((int) $spans[0]['startTimeUnixNano'] - (int) (microtime(true) * 1e9)))->toBeLessThan(5_000_000_000);

    $status = collect($spans[0]['attributes'])->firstWhere('key', 'http.response.status_code');
    expect($status['value'])->toBe(['intValue' => '200']);
});

it('sends the service name and version from config', function () {
    $this->withOwlConfig(['service' => 'billing', 'version' => '1.4.2']);

    Route::get('/ok', fn () => 'ok');
    $this->get('/ok');

    $resource = $this->transport::decode($this->transport->payloads[0]['resourceSpans'][0]['resource']['attributes']);

    expect($resource['service.name'])->toBe('billing')
        ->and($resource['service.version'])->toBe('1.4.2');
});

it('encodes attribute types', function () {
    expect(Encoder::attributes([
        'string' => 'value',
        'int' => 42,
        'float' => 0.5,
        'bool' => true,
        'null' => null,
    ]))->toBe([
        ['key' => 'string', 'value' => ['stringValue' => 'value']],
        ['key' => 'int', 'value' => ['intValue' => '42']],
        ['key' => 'float', 'value' => ['doubleValue' => 0.5]],
        ['key' => 'bool', 'value' => ['boolValue' => true]],
    ]);
});
