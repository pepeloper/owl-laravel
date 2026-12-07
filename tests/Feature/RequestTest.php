<?php

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Pepeloper\Owl\Tests\Fixtures\User;

it('traces a request with its route, status, user and queries', function () {
    $user = User::create(['name' => 'Pepe', 'email' => 'pepe@example.com']);

    Route::get('/users/{user}', function (string $user) {
        DB::table('users')->where('email', 'secret@example.com')->first();

        return User::findOrFail($user)->name;
    });

    $this->actingAs($user)->get("/users/{$user->id}")->assertOk();

    $roots = $this->transport->roots();
    expect($roots)->toHaveCount(1);

    $root = $roots[0];
    expect($root['name'])->toBe('GET /users/{user}')
        ->and($root['kind'])->toBe(2)
        ->and($root['status'])->toBe(['code' => 0])
        ->and($root['attrs'])->toMatchArray([
            'owl.execution.type' => 'request',
            'http.request.method' => 'GET',
            'http.route' => '/users/{user}',
            'url.path' => "/users/{$user->id}",
            'http.response.status_code' => 200,
            'user.id' => (string) $user->id,
            'user.name' => 'Pepe',
        ]);

    $queries = $this->transport->childrenOf($root);
    expect($queries)->toHaveCount(2);

    foreach ($queries as $query) {
        expect($query['kind'])->toBe(3)
            ->and($query['traceId'])->toBe($root['traceId'])
            ->and($query['name'])->toBe('SELECT users')
            ->and($query['attrs']['db.system.name'])->toBe('sqlite')
            ->and($query['attrs']['db.namespace'])->toBe(':memory:')
            ->and($query['attrs']['db.query.text'])->toContain('?')
            ->and($query['attrs']['db.query.text'])->not->toContain('secret@example.com')
            ->and((int) $query['startTimeUnixNano'])->toBeGreaterThanOrEqual((int) $root['startTimeUnixNano'])
            ->and((int) $query['endTimeUnixNano'])->toBeLessThanOrEqual((int) $root['endTimeUnixNano']);
    }
});

it('falls back to the path when no route matches', function () {
    $this->get('/missing?token=abc')->assertNotFound();

    $root = $this->transport->roots()[0];

    expect($root['name'])->toBe('GET /missing')
        ->and($root['attrs'])->not->toHaveKey('http.route')
        ->and($root['attrs']['http.response.status_code'])->toBe(404)
        ->and($root['attrs'])->not->toHaveKey('user.id')
        ->and($root['status']['code'])->toBe(0);
});

it('marks 5xx responses as errors', function () {
    Route::get('/down', fn () => response('nope', 503));

    $this->get('/down')->assertStatus(503);

    expect($this->transport->roots()[0]['status'])->toBe(['code' => 2, 'message' => 'HTTP 503']);
});

it('ships one trace per request', function () {
    Route::get('/ping', fn () => 'pong');

    $this->get('/ping');
    $this->get('/ping');

    $roots = $this->transport->roots();

    expect($roots)->toHaveCount(2)
        ->and($roots[0]['traceId'])->not->toBe($roots[1]['traceId']);
});

it('records body sizes, client and request headers with sensitive values redacted', function () {
    Route::post('/echo', fn () => 'hello');

    $this->withHeaders([
        'Authorization' => 'Bearer abc123',
        'Cookie' => 'session=xyz',
        'X-Trace' => 'yes',
        'User-Agent' => 'OwlTest/1.0',
    ])->postJson('/echo', ['a' => 1])->assertOk();

    $attrs = $this->transport->roots()[0]['attrs'];

    expect($attrs)->toMatchArray([
        'http.request.body.size' => strlen('{"a":1}'),
        'http.response.body.size' => 5,
        'client.address' => '127.0.0.1',
        'user_agent.original' => 'OwlTest/1.0',
    ]);

    $headers = json_decode($attrs['owl.request.headers'], true, flags: JSON_THROW_ON_ERROR);

    expect($headers)->toMatchArray([
        'authorization' => '[13 bytes redacted]',
        'cookie' => '[11 bytes redacted]',
        'x-trace' => 'yes',
        'user-agent' => 'OwlTest/1.0',
        'content-type' => 'application/json',
    ])->and($attrs['owl.request.headers'])->not->toContain('abc123', 'xyz');
});

it('redacts the configured headers', function () {
    $this->withOwlConfig(['redact_headers' => ['x-api-key']]);

    Route::get('/key', fn () => 'ok');

    $this->withHeaders(['X-Api-Key' => 'k-123', 'Authorization' => 'Bearer abc'])->get('/key')->assertOk();

    $headers = json_decode($this->transport->roots()[0]['attrs']['owl.request.headers'], true);

    expect($headers['x-api-key'])->toBe('[5 bytes redacted]')
        ->and($headers['authorization'])->toBe('Bearer abc');
});

it('caps the request headers', function () {
    Route::get('/big', fn () => 'ok');

    $this->withHeaders([
        'X-One' => str_repeat('a', 5_000),
        'X-Two' => str_repeat('b', 3_000),
        'X-Three' => str_repeat('c', 3_000),
        'X-Four' => str_repeat('d', 3_000),
        'X-Five' => str_repeat('e', 3_000),
    ])->get('/big')->assertOk();

    $json = $this->transport->roots()[0]['attrs']['owl.request.headers'];
    $headers = json_decode($json, true, flags: JSON_THROW_ON_ERROR);

    expect(strlen($json))->toBeLessThanOrEqual(8_192)
        ->and(strlen($headers['x-one']))->toBe(2_048)
        ->and($headers)->toHaveKey('host')
        ->and($headers)->not->toHaveKey('x-five');
});

it('uses Content-Length for streamed responses and omits unknown sizes', function () {
    Route::get('/download', fn () => response()->stream(fn () => print ('12345678'), 200, ['Content-Length' => 8]));
    Route::get('/stream', fn () => response()->stream(fn () => print ('chunk')));

    $this->get('/download')->assertOk();
    $this->get('/stream')->assertOk();

    [$download, $stream] = $this->transport->roots();

    expect($download['attrs']['http.response.body.size'])->toBe(8)
        ->and($stream['attrs'])->not->toHaveKey('http.response.body.size')
        ->and($stream['attrs'])->not->toHaveKey('http.request.body.size');
});
