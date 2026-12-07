<?php

namespace Pepeloper\Owl\Recorders;

use Illuminate\Contracts\Foundation\Application;
use Illuminate\Contracts\Queue\Job;
use Illuminate\Queue\Events\JobExceptionOccurred;
use Illuminate\Queue\Events\JobFailed;
use Illuminate\Queue\Events\JobProcessed;
use Illuminate\Queue\Events\JobProcessing;
use Illuminate\Queue\Events\Looping;
use Pepeloper\Owl\Execution;
use Pepeloper\Owl\Http\Middleware\TraceRequest;
use Pepeloper\Owl\SpanKind;
use Pepeloper\Owl\Tracer;
use Throwable;

final class JobRecorder
{
    public function __construct(
        private readonly Tracer $tracer,
        private readonly ?Application $app = null,
    ) {}

    /**
     * Carry the active trace and user context into async job payloads so Owl can
     * link queued jobs back to the request, command or job that dispatched them.
     *
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    public function payload(?string $connection, ?string $queue, array $payload): array
    {
        if ($connection === 'sync' || isset($payload['owl'])) {
            return [];
        }

        return $this->tracer->guard(function () use ($connection, $queue, $payload): array {
            $current = $this->tracer->current();

            if ($current === null) {
                return [];
            }

            $jobName = is_string($payload['displayName'] ?? null)
                ? $payload['displayName']
                : (is_string($payload['job'] ?? null) ? $payload['job'] : 'job');
            $now = $this->tracer->now();
            $dispatchSpan = $current->child("dispatch {$jobName}", SpanKind::PRODUCER, $now, $this->tracer->maxSpans());

            if ($dispatchSpan !== null) {
                $dispatchSpan->end = $now;
                $dispatchSpan->setAttributes([
                    'owl.span.type' => 'job_dispatch',
                    'owl.job.name' => $jobName,
                    'owl.job.connection' => $connection,
                    'messaging.destination.name' => $queue,
                    'messaging.message.id' => is_string($payload['uuid'] ?? null) ? $payload['uuid'] : null,
                ]);
            }

            $user = $this->app !== null ? TraceRequest::resolvedUser($this->app) : ['id' => null, 'name' => null];
            $userId = $user['id'] ?? (is_string($current->root->attributes['user.id'] ?? null) ? $current->root->attributes['user.id'] : null);
            $userName = $user['name'] ?? (is_string($current->root->attributes['user.name'] ?? null) ? $current->root->attributes['user.name'] : null);

            return [
                'owl' => array_filter([
                    'trace_id' => $current->root->traceId,
                    'span_id' => $dispatchSpan?->spanId ?? $current->root->spanId,
                    'execution' => $current->root->name,
                    'user_id' => $userId,
                    'user_name' => $userName,
                ], fn ($value) => $value !== null),
            ];
        }) ?? [];
    }

    public function processing(JobProcessing $event): void
    {
        $this->tracer->guard(function () use ($event) {
            $current = $this->tracer->current();

            if ($current !== null) {
                // A sync job inside a request, command or job belongs to it.
                if ($event->connectionName === 'sync' || $current->type !== Execution::JOB) {
                    return;
                }

                // A previous job in this worker never finished: drop it.
                $this->tracer->discard();
            }

            $job = $event->job;
            $owl = $job->payload()['owl'] ?? null;
            $owl = is_array($owl) ? $owl : [];

            $execution = $this->tracer->start(Execution::JOB, $job->resolveName(), SpanKind::CONSUMER, [
                'messaging.destination.name' => $job->getQueue(),
                'messaging.message.id' => $job->uuid(),
                'owl.job.connection' => $event->connectionName,
                'owl.job.attempts' => $job->attempts(),
                'owl.parent.trace_id' => is_string($owl['trace_id'] ?? null) ? $owl['trace_id'] : null,
                'owl.parent.span_id' => is_string($owl['span_id'] ?? null) ? $owl['span_id'] : null,
                'owl.parent.execution' => is_string($owl['execution'] ?? null) ? $owl['execution'] : null,
                'user.id' => is_string($owl['user_id'] ?? null) ? $owl['user_id'] : null,
                'user.name' => is_string($owl['user_name'] ?? null) ? $owl['user_name'] : null,
            ]);

            $execution->job = $job;
        });
    }

    public function processed(JobProcessed $event): void
    {
        $this->end($event->job, null, fn (Job $job) => $job->isReleased() ? 'released' : 'processed');
    }

    public function exceptionOccurred(JobExceptionOccurred $event): void
    {
        $this->end($event->job, $event->exception, fn (Job $job) => $job->hasFailed() ? 'failed' : 'released');
    }

    public function failed(JobFailed $event): void
    {
        $this->end($event->job, $event->exception, fn () => 'failed');
    }

    /**
     * Between jobs, nothing should be traced: clear anything left over and
     * ship the logs written since the last job.
     */
    public function looping(Looping $event): void
    {
        if ($this->tracer->current()?->type === Execution::JOB) {
            $this->tracer->discard();
        }

        // Logs written between jobs (a failed job's report, the worker itself).
        $this->tracer->flushLogs();
    }

    /**
     * @param  callable(Job): string  $status
     */
    private function end(Job $job, ?Throwable $exception, callable $status): void
    {
        $execution = $this->tracer->current();

        if ($execution === null || $execution->job !== $job) {
            return;
        }

        $this->tracer->guard(function () use ($execution, $job, $exception, $status) {
            if ($exception !== null) {
                // The worker reports it after this event: attach it now.
                $this->tracer->recordException($exception, handled: false);
            }

            $jobStatus = $status($job);

            $execution->root->setAttributes(['owl.job.status' => $jobStatus]);

            if ($jobStatus === 'failed') {
                $execution->fail('Job failed');
            }
        });

        $this->tracer->finish();
    }
}
