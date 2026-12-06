<?php

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;

it('caps child spans per execution and counts the dropped ones', function () {
    $this->withOwlConfig(['max_spans' => 3]);

    Route::get('/many', function () {
        foreach (range(1, 5) as $i) {
            DB::select('select ?', [$i]);
        }

        return 'ok';
    });

    $this->get('/many')->assertOk();

    $root = $this->transport->roots()[0];

    expect($this->transport->childrenOf($root))->toHaveCount(3)
        ->and($root['attrs']['owl.spans.dropped'])->toBe(2);
});

it('does not send the dropped attribute when nothing was dropped', function () {
    Route::get('/few', fn () => DB::select('select 1') ? 'ok' : 'ko');

    $this->get('/few')->assertOk();

    expect($this->transport->roots()[0]['attrs'])->not->toHaveKey('owl.spans.dropped');
});

it('does not keep state between executions', function () {
    $this->withOwlConfig(['max_spans' => 2]);

    Route::get('/two', function () {
        DB::select('select 1');
        DB::select('select 2');

        return 'ok';
    });

    $this->get('/two');
    $this->get('/two');

    [$first, $second] = $this->transport->roots();

    expect($this->transport->childrenOf($first))->toHaveCount(2)
        ->and($this->transport->childrenOf($second))->toHaveCount(2)
        ->and($second['attrs'])->not->toHaveKey('owl.spans.dropped');
});
