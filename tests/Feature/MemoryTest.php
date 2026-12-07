<?php

use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Route;
use Pepeloper\Owl\Tests\Fixtures\QueryingJob;

it('reports the peak memory of a request', function () {
    Route::get('/memory', fn () => 'ok');

    $this->get('/memory')->assertOk();

    $peak = $this->transport->roots()[0]['attrs']['owl.memory.peak'];

    expect($peak)->toBeInt()->toBeGreaterThan(0);
});

it('reports the peak memory of commands and jobs', function () {
    config(['queue.default' => 'database']);

    Artisan::command('owl:memory', fn () => 0);
    Artisan::call('owl:memory');

    QueryingJob::dispatch();
    Artisan::call('queue:work', ['--once' => true]);

    $roots = $this->transport->roots();

    expect($roots)->toHaveCount(2);

    foreach ($roots as $root) {
        expect($root['attrs']['owl.memory.peak'])->toBeInt()->toBeGreaterThan(0);
    }
});
