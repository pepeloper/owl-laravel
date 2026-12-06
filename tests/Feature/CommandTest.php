<?php

use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;

it('traces an artisan command with its queries and exit code', function () {
    Artisan::command('owl:demo', function () {
        DB::select('select 1');
    });

    Artisan::call('owl:demo');

    $roots = $this->transport->roots();
    expect($roots)->toHaveCount(1);

    $root = $roots[0];
    expect($root['name'])->toBe('owl:demo')
        ->and($root['kind'])->toBe(1)
        ->and($root['status'])->toBe(['code' => 0])
        ->and($root['attrs'])->toMatchArray([
            'owl.execution.type' => 'command',
            'process.exit.code' => 0,
        ])
        ->and($this->transport->childrenOf($root))->toHaveCount(1);
});

it('marks commands with a non-zero exit code as errors', function () {
    Artisan::command('owl:fails', fn () => 3);

    Artisan::call('owl:fails');

    // Shipped once the app terminates (or a late exception report arrives).
    expect($this->transport->payloads)->toBeEmpty();

    $this->app->terminate();

    $root = $this->transport->roots()[0];
    expect($root['attrs']['process.exit.code'])->toBe(3)
        ->and($root['status'])->toBe(['code' => 2, 'message' => 'Exit code 3']);
});

it('attaches the exception reported after a command crashed', function () {
    Artisan::command('owl:crash', fn () => throw new RuntimeException('Command crashed'));

    try {
        Artisan::call('owl:crash');
    } catch (RuntimeException $e) {
        // The console kernel reports it after CommandFinished.
        report($e);
    }

    $roots = $this->transport->roots();
    expect($roots)->toHaveCount(1)
        ->and($roots[0]['name'])->toBe('owl:crash')
        ->and($roots[0]['status']['code'])->toBe(2)
        ->and($roots[0]['events'][0]['attrs']['exception.message'])->toBe('Command crashed');
});

it('keeps nested commands inside the outer one', function () {
    Artisan::command('owl:inner', function () {
        DB::select('select 1');
    });
    Artisan::command('owl:outer', function () {
        Artisan::call('owl:inner');
    });

    Artisan::call('owl:outer');

    $roots = $this->transport->roots();
    expect($roots)->toHaveCount(1)
        ->and($roots[0]['name'])->toBe('owl:outer')
        ->and($this->transport->childrenOf($roots[0]))->toHaveCount(1);
});

it('ignores built-in noisy commands', function (string $command) {
    Artisan::command($command, fn () => DB::select('select 1'));

    Artisan::call($command);

    expect($this->transport->payloads)->toBeEmpty();
})->with(['horizon:status', 'schedule:run', 'octane:status', 'inertia:start-ssr']);

it('ignores configured commands', function () {
    $this->withOwlConfig(['ignore_commands' => ['reports:*']]);

    Artisan::command('reports:daily', fn () => DB::select('select 1'));

    Artisan::call('reports:daily');

    expect($this->transport->payloads)->toBeEmpty();
});
