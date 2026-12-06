<?php

use Illuminate\Support\Collection;
use Pepeloper\Owl\ExceptionFormatter;

function owlDeepThrow(int $depth): never
{
    $depth === 0 ? throw new DomainException('Deep') : owlDeepThrow($depth - 1);
}

it('makes paths relative to the base path and flags vendor frames', function () {
    $formatter = new ExceptionFormatter(dirname(__DIR__, 2));

    // Thrown from inside a vendor package (Collection) through app code (this file).
    try {
        (new Collection([1]))->each(fn () => throw new RuntimeException('From a callback'));
    } catch (RuntimeException $e) {
        $frames = $formatter->frames($e);
    }

    expect($frames[0])->toMatchArray([
        'file' => 'tests/Unit/ExceptionFormatterTest.php',
        'in_app' => true,
    ]);

    $vendor = collect($frames)->first(fn ($frame) => str_starts_with((string) $frame['file'], 'vendor/'));
    expect($vendor)->not->toBeNull()
        ->and($vendor['in_app'])->toBeFalse();

    // Each frame pairs a location with the function executing there:
    // Collection::each runs in vendor code, and was called from this file.
    $each = collect($frames)->search(fn ($frame) => $frame['class'] === Collection::class && $frame['function'] === 'each');
    expect($frames[$each]['file'])->toStartWith('vendor/laravel/framework/')
        ->and($frames[$each + 1]['file'])->toBe('tests/Unit/ExceptionFormatterTest.php')
        ->and($frames[$each + 1]['in_app'])->toBeTrue();

    expect(end($frames)['function'])->toBe('{main}');
});

it('caps the frames attribute at 50', function () {
    $formatter = new ExceptionFormatter(dirname(__DIR__, 2));

    try {
        owlDeepThrow(80);
    } catch (DomainException $e) {
        $attributes = $formatter->attributes($e);
    }

    $frames = json_decode($attributes['owl.exception.frames'], true);

    expect($frames)->toHaveCount(50)
        ->and($frames[0]['function'])->toBe('owlDeepThrow')
        ->and($attributes['code.file.path'])->toBe('tests/Unit/ExceptionFormatterTest.php')
        ->and(substr_count($attributes['exception.stacktrace'], "\n"))->toBeGreaterThan(80);
});

it('includes previous exceptions in the stacktrace', function () {
    $formatter = new ExceptionFormatter(dirname(__DIR__, 2));

    $e = new RuntimeException('Outer', previous: new LogicException('Inner'));

    expect($formatter->stacktrace($e))->toContain('Caused by: LogicException: Inner');
});
