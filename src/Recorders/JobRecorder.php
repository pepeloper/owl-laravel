<?php

namespace Pepeloper\Owl\Recorders;

use Illuminate\Contracts\Queue\Job;
use Illuminate\Queue\Events\JobExceptionOccurred;
use Illuminate\Queue\Events\JobFailed;
use Illuminate\Queue\Events\JobProcessed;
use Illuminate\Queue\Events\JobProcessing;
use Illuminate\Queue\Events\Looping;
use Pepeloper\Owl\Execution;
use Pepeloper\Owl\SpanKind;
use Pepeloper\Owl\Tracer;
use Throwable;

final class JobRecorder
{
    public function __construct(private readonly Tracer $tracer) {}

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

            $execution = $this->tracer->start(Execution::JOB, $job->resolveName(), SpanKind::CONSUMER, [
                'messaging.destination.name' => $job->getQueue(),
                'messaging.message.id' => $job->uuid(),
                'owl.job.connection' => $event->connectionName,
                'owl.job.attempts' => $job->attempts(),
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
     * Between jobs, nothing should be traced: clear anything left over.
     */
    public function looping(Looping $event): void
    {
        if ($this->tracer->current()?->type === Execution::JOB) {
            $this->tracer->discard();
        }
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
                $this->tracer->recordException($exception);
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
