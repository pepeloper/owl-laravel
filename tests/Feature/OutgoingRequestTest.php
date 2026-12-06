<?php

use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Route;

it('records outgoing HTTP calls as client spans', function () {
    Http::fake([
        'api.example.com/*' => Http::response('created', 201),
        'down.example.com/*' => Http::response('oops', 500),
    ]);

    Route::get('/calls', function () {
        Http::post('https://user:pass@api.example.com/v1/things?token=secret#frag', ['a' => 1]);
        Http::get('https://down.example.com/health');

        return 'ok';
    });

    $this->get('/calls')->assertOk();

    $root = $this->transport->roots()[0];
    [$created, $failed] = $this->transport->childrenOf($root);

    expect($created['name'])->toBe('POST api.example.com')
        ->and($created['kind'])->toBe(3)
        ->and($created['attrs'])->toMatchArray([
            'http.request.method' => 'POST',
            'url.full' => 'https://api.example.com/v1/things',
            'server.address' => 'api.example.com',
            'http.response.status_code' => 201,
        ])
        ->and($created['status'])->toBe(['code' => 0])
        ->and((int) $created['endTimeUnixNano'])->toBeGreaterThanOrEqual((int) $created['startTimeUnixNano']);

    expect($failed['name'])->toBe('GET down.example.com')
        ->and($failed['attrs']['http.response.status_code'])->toBe(500)
        ->and($failed['status'])->toBe(['code' => 2, 'message' => 'HTTP 500']);

    // A failing outgoing call does not fail the request.
    expect($root['status']['code'])->toBe(0);
});

it('records connection failures', function () {
    Http::fake(['*' => Http::failedConnection('Could not resolve host')]);

    Route::get('/offline', function () {
        try {
            Http::get('https://offline.example.com/ping');
        } catch (Throwable) {
            //
        }

        return 'ok';
    });

    $this->get('/offline')->assertOk();

    $span = $this->transport->childrenOf($this->transport->roots()[0])[0];

    expect($span['name'])->toBe('GET offline.example.com')
        ->and($span['status']['code'])->toBe(2)
        ->and($span['attrs'])->toHaveKey('error.type');
});
