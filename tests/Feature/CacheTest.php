<?php

use Illuminate\Cache\Events\KeyWriteFailed;
use Illuminate\Cache\Events\WritingKey;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Route;

beforeEach(function () {
    config(['cache.default' => 'array']);
});

it('records cache reads, writes and deletes as child spans', function () {
    Route::get('/cache', function () {
        Cache::put('user:1', 'Pepe', 60);
        Cache::get('user:1');
        Cache::get('user:2');
        Cache::forget('user:1');
        Cache::forget('user:3');

        return 'ok';
    });

    $this->get('/cache')->assertOk();

    $root = $this->transport->roots()[0];
    $spans = $this->transport->childrenOf($root);

    expect(array_column($spans, 'name'))->toBe([
        'cache write',
        'cache hit',
        'cache miss',
        'cache delete',
        'cache delete_failed',
    ]);

    expect($spans[0]['kind'])->toBe(3)
        ->and($spans[0]['status'])->toBe(['code' => 0])
        ->and($spans[0]['attrs'])->toBe([
            'owl.span.type' => 'cache',
            'owl.cache.event' => 'write',
            'owl.cache.key' => 'user:1',
            'owl.cache.store' => 'array',
        ])
        ->and((int) $spans[0]['endTimeUnixNano'])->toBeGreaterThanOrEqual((int) $spans[0]['startTimeUnixNano']);

    expect($spans[1]['attrs'])->toMatchArray(['owl.cache.event' => 'hit', 'owl.cache.key' => 'user:1'])
        ->and($spans[2]['attrs'])->toMatchArray(['owl.cache.event' => 'miss', 'owl.cache.key' => 'user:2'])
        ->and($spans[3]['attrs'])->toMatchArray(['owl.cache.event' => 'delete', 'owl.cache.key' => 'user:1'])
        ->and($spans[4]['attrs'])->toMatchArray(['owl.cache.event' => 'delete_failed', 'owl.cache.key' => 'user:3'])
        ->and($spans[4]['status'])->toBe(['code' => 2, 'message' => 'Cache delete failed']);

    // A failed cache operation does not fail the request.
    expect($root['status']['code'])->toBe(0);
});

it('records failed writes as errors', function () {
    Route::get('/cache-fail', function () {
        Event::dispatch(new WritingKey('redis', 'report', 'value', 60));
        Event::dispatch(new KeyWriteFailed('redis', 'report', 'value', 60));

        return 'ok';
    });

    $this->get('/cache-fail')->assertOk();

    $span = $this->transport->childrenOf($this->transport->roots()[0])[0];

    expect($span['name'])->toBe('cache write_failed')
        ->and($span['attrs'])->toMatchArray([
            'owl.cache.event' => 'write_failed',
            'owl.cache.key' => 'report',
            'owl.cache.store' => 'redis',
        ])
        ->and($span['status'])->toBe(['code' => 2, 'message' => 'Cache write failed']);
});

it('records keys read with many() without a start event', function () {
    Route::get('/cache-many', function () {
        Cache::put('a', 1, 60);

        Cache::many(['a', 'b']);

        return 'ok';
    });

    $this->get('/cache-many')->assertOk();

    $spans = $this->transport->childrenOf($this->transport->roots()[0]);

    expect(array_column($spans, 'name'))->toBe(['cache write', 'cache hit', 'cache miss']);
});

it('skips the framework\'s own cache keys', function () {
    Route::get('/cache-internal', function () {
        Cache::get('illuminate:queue:restart');
        Cache::forever('illuminate:foundation:down', true);

        return 'ok';
    });

    $this->get('/cache-internal')->assertOk();

    expect($this->transport->childrenOf($this->transport->roots()[0]))->toBeEmpty();
});

it('ignores cache calls outside an execution', function () {
    Cache::put('outside', 1, 60);
    Cache::get('outside');

    expect($this->transport->payloads)->toBeEmpty();
});

it('caps long cache keys', function () {
    Route::get('/cache-long', function () {
        Cache::get(str_repeat('k', 5_000));

        return 'ok';
    });

    $this->get('/cache-long')->assertOk();

    $span = $this->transport->childrenOf($this->transport->roots()[0])[0];

    expect(strlen($span['attrs']['owl.cache.key']))->toBe(1_000);
});
