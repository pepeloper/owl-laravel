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
