<?php

use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Route;
use Pepeloper\Owl\Tests\Fixtures\FailingJob;
use Pepeloper\Owl\Tests\Fixtures\QueryingJob;

it('traces a successful job run by a worker', function () {
    config(['queue.default' => 'database']);

    QueryingJob::dispatch()->onQueue('emails');

    Artisan::call('queue:work', ['--once' => true, '--queue' => 'emails']);

    $roots = $this->transport->roots();
    expect($roots)->toHaveCount(1);

    $root = $roots[0];
    expect($root['name'])->toBe(QueryingJob::class)
        ->and($root['kind'])->toBe(5)
        ->and($root['status'])->toBe(['code' => 0])
        ->and($root['attrs'])->toMatchArray([
            'owl.execution.type' => 'job',
            'messaging.destination.name' => 'emails',
            'owl.job.connection' => 'database',
            'owl.job.attempts' => 1,
            'owl.job.status' => 'processed',
        ]);

    // The job's own query, plus the worker deleting the job from the jobs table.
    expect(array_column($this->transport->childrenOf($root), 'name'))->toContain('SELECT users', 'DELETE jobs');
});

it('traces a failed job once, with its exception', function () {
    config(['queue.default' => 'database']);

    FailingJob::dispatch();

    Artisan::call('queue:work', ['--once' => true]);

    // The worker reports the exception after the job ends: it must not become a second trace.
    $roots = $this->transport->roots();
    expect($roots)->toHaveCount(1);

    $root = $roots[0];
    expect($root['name'])->toBe(FailingJob::class)
        ->and($root['status']['code'])->toBe(2)
        ->and($root['attrs']['owl.job.status'])->toBe('failed')
        ->and($root['events'])->toHaveCount(1)
        ->and($root['events'][0]['attrs']['exception.message'])->toBe('The job broke');
});

it('traces sync jobs dispatched outside an execution', function () {
    QueryingJob::dispatch();

    $root = $this->transport->roots()[0];

    expect($root['attrs']['owl.execution.type'])->toBe('job')
        ->and($root['attrs']['owl.job.connection'])->toBe('sync');
});

it('keeps sync jobs inside the request that dispatched them', function () {
    Route::get('/dispatch', function () {
        QueryingJob::dispatch();

        return 'ok';
    });

    $this->get('/dispatch')->assertOk();

    $roots = $this->transport->roots();
    expect($roots)->toHaveCount(1)
        ->and($roots[0]['attrs']['owl.execution.type'])->toBe('request')
        ->and($this->transport->childrenOf($roots[0]))->toHaveCount(1);
});
