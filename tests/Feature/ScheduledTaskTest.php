<?php

use Illuminate\Console\Events\ScheduledBackgroundTaskFinished;
use Illuminate\Console\Events\ScheduledTaskFailed;
use Illuminate\Console\Events\ScheduledTaskFinished;
use Illuminate\Console\Events\ScheduledTaskSkipped;
use Illuminate\Console\Events\ScheduledTaskStarting;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Console\Scheduling\ScheduledTaskSkipReason;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Pepeloper\Owl\Tracer;

it('traces a scheduled task with its cron, timezone, flags and queries', function () {
    $schedule = app(Schedule::class);
    $task = $schedule->command('app:sync-orders --force')
        ->everyFiveMinutes()
        ->timezone('Europe/Madrid')
        ->withoutOverlapping()
        ->onOneServer();

    Event::dispatch(new ScheduledTaskStarting($task));
    DB::table('users')->count();
    Event::dispatch(new ScheduledTaskFinished($task, 0.12));

    $roots = $this->transport->roots();
    expect($roots)->toHaveCount(1);

    $root = $roots[0];
    expect($root['name'])->toBe('app:sync-orders --force')
        ->and($root['kind'])->toBe(1)
        ->and($root['status'])->toBe(['code' => 0])
        ->and($root['attrs'])->toMatchArray([
            'owl.execution.type' => 'scheduled_task',
            'owl.task.expression' => '*/5 * * * *',
            'owl.task.timezone' => 'Europe/Madrid',
            'owl.task.status' => 'processed',
            'owl.task.without_overlapping' => true,
            'owl.task.on_one_server' => true,
            'owl.task.run_in_background' => false,
            'owl.task.even_in_maintenance_mode' => false,
        ])
        ->and($root['attrs']['owl.task.mutex'])->toBe($task->mutexName())
        ->and($this->transport->childrenOf($root))->toHaveCount(1);
});

it('traces a failed scheduled task with its exception', function () {
    $schedule = app(Schedule::class);
    $task = $schedule->call(fn () => null)->name('sync-inventory')->hourly();

    Event::dispatch(new ScheduledTaskStarting($task));
    $exception = new RuntimeException('Inventory API down');
    Event::dispatch(new ScheduledTaskFailed($task, $exception, 0.4));
    report($exception);

    $roots = $this->transport->roots();
    expect($roots)->toHaveCount(1);

    $root = $roots[0];
    expect($root['name'])->toBe('sync-inventory')
        ->and($root['status']['code'])->toBe(2)
        ->and($root['attrs']['owl.task.status'])->toBe('failed')
        ->and($root['events'])->toHaveCount(1)
        ->and($root['events'][0]['attrs']['exception.message'])->toBe('Inventory API down')
        ->and($root['events'][0]['attrs']['owl.exception.handled'])->toBeFalse();
});

it('attaches the failure when a scheduled command exits non-zero after ScheduledTaskFinished', function () {
    $schedule = app(Schedule::class);
    $task = $schedule->command('app:broken')->daily();
    $task->exitCode = 1;

    Event::dispatch(new ScheduledTaskStarting($task));
    Event::dispatch(new ScheduledTaskFinished($task, 0.2));
    $exception = new RuntimeException('Scheduled command failed with exit code [1].');
    Event::dispatch(new ScheduledTaskFailed($task, $exception, 0.2));
    report($exception);

    $roots = $this->transport->roots();
    expect($roots)->toHaveCount(1);

    $root = $roots[0];
    expect($root['status']['code'])->toBe(2)
        ->and($root['attrs']['owl.task.status'])->toBe('failed')
        ->and($root['attrs']['process.exit.code'])->toBe(1)
        ->and($root['events'])->toHaveCount(1);
});

it('traces skipped scheduled tasks', function () {
    $schedule = app(Schedule::class);
    $task = $schedule->command('app:cleanup')->daily();

    Event::dispatch(new ScheduledTaskSkipped($task));

    $roots = $this->transport->roots();
    expect($roots)->toHaveCount(1);

    $root = $roots[0];
    expect($root['name'])->toBe('app:cleanup')
        ->and($root['status'])->toBe(['code' => 0])
        ->and($root['attrs'])->toMatchArray([
            'owl.execution.type' => 'scheduled_task',
            'owl.task.expression' => '0 0 * * *',
            'owl.task.status' => 'skipped',
        ])
        ->and($root['attrs'])->not->toHaveKey('owl.task.skip_reason');
});

it('records why a scheduled task was skipped', function () {
    $schedule = app(Schedule::class);
    $task = $schedule->command('app:cleanup')->daily();

    Event::dispatch(new ScheduledTaskSkipped($task, ScheduledTaskSkipReason::ConditionNotMet));

    $roots = $this->transport->roots();
    expect($roots)->toHaveCount(1);

    $root = $roots[0];
    expect($root['name'])->toBe('app:cleanup')
        ->and($root['status'])->toBe(['code' => 0])
        ->and($root['attrs'])->toMatchArray([
            'owl.execution.type' => 'scheduled_task',
            'owl.task.expression' => '0 0 * * *',
            'owl.task.status' => 'skipped',
            'owl.task.skip_reason' => ScheduledTaskSkipReason::ConditionNotMet->value,
        ]);
})->skip(! enum_exists(ScheduledTaskSkipReason::class), 'Laravel 12 has no skip reasons');

it('records the background launch for monitoring and a single terminal execution', function (int $code) {
    $makeTask = fn () => app(Schedule::class)->command('app:sync')
        ->everyFiveMinutes()->timezone('Europe/Madrid')->runInBackground();

    $task = $makeTask();
    Event::dispatch(new ScheduledTaskStarting($task));
    Event::dispatch(new ScheduledTaskFinished($task, 0.1));

    $launch = $this->transport->roots();
    expect(app(Tracer::class)->current())->toBeNull()
        ->and($launch)->toHaveCount(1)
        ->and($launch[0]['attrs'])->toMatchArray([
            'owl.execution.type' => 'scheduled_task_dispatch',
            'owl.task.status' => 'dispatched',
            'owl.task.mutex' => $task->mutexName(),
            'owl.task.expression' => '*/5 * * * *',
            'owl.task.timezone' => 'Europe/Madrid',
        ])->not->toHaveKey('process.exit.code');

    // Laravel calls schedule:finish in a fresh process with only the mutex and exit code.
    $this->withOwlConfig([]);
    $makeTask();
    Artisan::call('schedule:finish', ['id' => $task->mutexName(), 'code' => $code]);

    $roots = $this->transport->roots();
    expect($roots)->toHaveCount(1)
        ->and($roots[0]['attrs'])->toMatchArray([
            'owl.execution.type' => 'scheduled_task',
            'owl.task.status' => $code === 0 ? 'processed' : 'failed',
            'owl.task.background' => true,
            'owl.task.mutex' => $task->mutexName(),
            'owl.task.expression' => '*/5 * * * *',
            'owl.task.timezone' => 'Europe/Madrid',
            'process.exit.code' => $code,
        ])
        ->and($roots[0]['status']['code'])->toBe($code === 0 ? 0 : 2)
        ->and($roots[0]['startTimeUnixNano'])->toBe($roots[0]['endTimeUnixNano'])
        ->and(app(Tracer::class)->current())->toBeNull();
})->with([0, 1]);

it('leaves an unrelated execution alone when a background task finishes', function () {
    $other = app(Schedule::class)->command('app:foreground');
    $background = app(Schedule::class)->command('app:sync')->runInBackground();

    Event::dispatch(new ScheduledTaskStarting($other));
    Event::dispatch(new ScheduledTaskFinished($background, 0.1));
    Event::dispatch(new ScheduledBackgroundTaskFinished($background));
    Event::dispatch(new ScheduledTaskFinished($other, 0.5));

    expect($this->transport->roots())->toHaveCount(1)
        ->and($this->transport->roots()[0]['name'])->toBe('app:foreground');
});
