<?php

use Illuminate\Support\Facades\Route;

it('drops sampled-out executions', function () {
    $this->withOwlConfig(['sample_rate' => 0.0]);

    Route::get('/ok', fn () => 'ok');

    $this->get('/ok')->assertOk();

    expect($this->transport->payloads)->toBeEmpty();
});

it('always keeps executions with an exception', function () {
    $this->withOwlConfig(['sample_rate' => 0.0]);

    Route::get('/boom', fn () => throw new RuntimeException('Kept'));

    $this->get('/boom')->assertServerError();

    $roots = $this->transport->roots();
    expect($roots)->toHaveCount(1)
        ->and($roots[0]['attrs']['owl.sample_rate'])->toBe(0.0)
        ->and($roots[0]['events'][0]['attrs']['exception.message'])->toBe('Kept');
});

it('always keeps 5xx responses', function () {
    $this->withOwlConfig(['sample_rate' => 0.0]);

    Route::get('/down', fn () => abort(502));

    $this->get('/down')->assertStatus(502);

    expect($this->transport->roots())->toHaveCount(1);
});

it('keeps everything at the default rate', function () {
    Route::get('/ok', fn () => 'ok');

    $this->get('/ok');

    expect($this->transport->roots()[0]['attrs']['owl.sample_rate'])->toBe(1.0);
});
