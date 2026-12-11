<?php

namespace Pepeloper\Owl\Recorders;

use BackedEnum;
use DateTimeZone;
use Illuminate\Console\Events\ScheduledBackgroundTaskFinished;
use Illuminate\Console\Events\ScheduledTaskFailed;
use Illuminate\Console\Events\ScheduledTaskFinished;
use Illuminate\Console\Events\ScheduledTaskSkipped;
use Illuminate\Console\Events\ScheduledTaskStarting;
use Illuminate\Console\Scheduling\Event;
use Pepeloper\Owl\Execution;
use Pepeloper\Owl\SpanKind;
use Pepeloper\Owl\Tracer;

final class ScheduledTaskRecorder
{
    public function __construct(
        private readonly Tracer $tracer,
        private readonly string $defaultTimezone = 'UTC',
    ) {}

    public function starting(ScheduledTaskStarting $event): void
    {
        $this->tracer->guard(function () use ($event) {
            $current = $this->tracer->current();

            if ($current !== null) {
                if ($current->type !== Execution::SCHEDULED_TASK) {
                    return;
                }

                $this->tracer->discard();
            }

            $task = $event->task;

            $execution = $this->tracer->start(
                Execution::SCHEDULED_TASK,
                $this->name($task),
                SpanKind::INTERNAL,
                $this->attributes($task),
            );

            $execution->task = $task;
        });
    }

    public function finished(ScheduledTaskFinished $event): void
    {
        $execution = $this->tracer->current();

        if ($execution === null || $execution->task !== $event->task) {
            return;
        }

        if ($event->task->runInBackground) {
            // The monitor needs the launch time even if the command takes hours to finish.
            $execution->root->setAttributes([
                'owl.execution.type' => 'scheduled_task_dispatch',
                'owl.task.status' => 'dispatched',
            ]);
            $this->tracer->finish();

            return;
        }

        $this->recordResult($execution, $event->task->exitCode);

        // ScheduleRunCommand throws right after ScheduledTaskFinished when a
        // foreground command exits non-zero; linger so ScheduledTaskFailed attaches to it.
        if ($event->task->exitCode !== null && $event->task->exitCode !== 0) {
            $this->tracer->finishAndLinger();

            return;
        }

        $this->tracer->finish();
    }

    public function backgroundFinished(ScheduledBackgroundTaskFinished $event): void
    {
        $this->tracer->guard(function () use ($event) {
            if ($this->tracer->current() !== null) {
                return;
            }

            $task = $event->task;
            $now = $this->tracer->now();

            $execution = $this->tracer->start(
                Execution::SCHEDULED_TASK,
                $this->name($task),
                SpanKind::INTERNAL,
                $this->attributes($task) + ['owl.task.background' => true],
                $now,
            );
            $this->recordResult($execution, $task->exitCode);
            $execution->root->end = $now;

            $this->tracer->finish();
        });
    }

    private function recordResult(Execution $execution, ?int $exitCode): void
    {
        $failed = $exitCode !== null && $exitCode !== 0;
        $execution->root->setAttributes([
            'owl.task.status' => $failed ? 'failed' : 'processed',
            'process.exit.code' => $exitCode,
        ]);

        if ($failed) {
            $execution->fail("Exit code {$exitCode}");
        }
    }

    public function failed(ScheduledTaskFailed $event): void
    {
        $execution = $this->tracer->current();

        if ($execution !== null && $execution->task === $event->task) {
            $this->tracer->guard(function () use ($execution, $event) {
                $this->tracer->recordException($event->exception, handled: false);
                $execution->root->setAttributes([
                    'owl.task.status' => 'failed',
                    'process.exit.code' => $event->task->exitCode,
                ]);
                $execution->fail('Scheduled task failed');
            });

            $this->tracer->finish();

            return;
        }

        $lingering = $this->tracer->lingering();

        if ($lingering !== null && $lingering->type === Execution::SCHEDULED_TASK) {
            $this->tracer->guard(function () use ($lingering, $event) {
                $lingering->root->setAttributes([
                    'owl.task.status' => 'failed',
                    'process.exit.code' => $event->task->exitCode,
                ]);
                $this->tracer->recordException($event->exception, handled: false);
            });
        }
    }

    public function skipped(ScheduledTaskSkipped $event): void
    {
        $this->tracer->guard(function () use ($event) {
            if ($this->tracer->current() !== null) {
                return;
            }

            $task = $event->task;
            $now = $this->tracer->now();
            // Laravel 12 has no skip reason on the event.
            $raw = property_exists($event, 'reason') ? $event->reason : null;
            $reason = match (true) {
                $raw instanceof BackedEnum => (string) $raw->value,
                is_string($raw) && $raw !== '' => $raw,
                default => null,
            };

            $execution = $this->tracer->start(
                Execution::SCHEDULED_TASK,
                $this->name($task),
                SpanKind::INTERNAL,
                $this->attributes($task) + [
                    'owl.task.status' => 'skipped',
                    'owl.task.skip_reason' => $reason,
                ],
                $now,
            );
            $execution->root->end = $now;

            $this->tracer->finish();
        });
    }

    /**
     * @return array<string, string|int|float|bool|null>
     */
    private function attributes(Event $task): array
    {
        $timezone = match (true) {
            $task->timezone instanceof DateTimeZone => $task->timezone->getName(),
            is_string($task->timezone) && $task->timezone !== '' => $task->timezone,
            default => $this->defaultTimezone,
        };

        return [
            'owl.task.expression' => $task->expression,
            'owl.task.timezone' => $timezone,
            'owl.task.mutex' => $task->mutexName(),
            'owl.task.without_overlapping' => (bool) $task->withoutOverlapping,
            'owl.task.on_one_server' => (bool) $task->onOneServer,
            'owl.task.run_in_background' => (bool) $task->runInBackground,
            'owl.task.even_in_maintenance_mode' => (bool) $task->evenInMaintenanceMode,
        ];
    }

    private function name(Event $task): string
    {
        if (is_string($task->description) && $task->description !== '') {
            return $task->description;
        }

        if (is_string($task->command) && $task->command !== '') {
            $normalized = preg_replace("/^['\"]?[^'\"\s]*php(?:[0-9.]*)?['\"]?\s+['\"]?[^'\"\s]*artisan['\"]?\s+/", '', trim($task->command));

            if (is_string($normalized) && $normalized !== '') {
                return $normalized;
            }
        }

        return $task->getSummaryForDisplay();
    }
}
