<?php

use Illuminate\Queue\Events\Looping;
use Illuminate\Support\Facades\DB;
use Pepeloper\Owl\Execution;
use Pepeloper\Owl\SpanKind;
use Pepeloper\Owl\Tracer;

it('discards a job left over when the worker loops', function () {
    $tracer = app(Tracer::class);
    $tracer->start(Execution::JOB, 'StaleJob', SpanKind::CONSUMER);

    event(new Looping('database', 'default'));

    expect($tracer->current())->toBeNull();

    DB::select('select 1');

    expect($this->transport->payloads)->toBeEmpty();
});

it('ignores queries when nothing is being traced', function () {
    DB::select('select 1');

    expect(app(Tracer::class)->current())->toBeNull()
        ->and($this->transport->payloads)->toBeEmpty();
});

it('caps exception events per execution', function () {
    $this->withOwlConfig(['max_events' => 2]);

    $tracer = app(Tracer::class);
    $tracer->start(Execution::COMMAND, 'owl:noisy', SpanKind::INTERNAL);

    foreach (range(1, 4) as $i) {
        report(new RuntimeException("Error {$i}"));
    }

    $tracer->finish();

    $root = $this->transport->roots()[0];

    expect($root['events'])->toHaveCount(2)
        ->and($root['attrs']['owl.events.dropped'])->toBe(2);
});
