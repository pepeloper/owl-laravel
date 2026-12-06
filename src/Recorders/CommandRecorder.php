<?php

namespace Pepeloper\Owl\Recorders;

use Illuminate\Console\Events\CommandFinished;
use Illuminate\Console\Events\CommandStarting;
use Illuminate\Support\Str;
use Pepeloper\Owl\Execution;
use Pepeloper\Owl\SpanKind;
use Pepeloper\Owl\Tracer;

final class CommandRecorder
{
    /**
     * @param  list<string>  $ignore
     */
    public function __construct(
        private readonly Tracer $tracer,
        private readonly array $ignore,
    ) {}

    public function starting(CommandStarting $event): void
    {
        if ($this->ignored($event->command)) {
            return;
        }

        $this->tracer->guard(function () use ($event) {
            $current = $this->tracer->current();

            // Artisan::call() inside a request, job or command belongs to it.
            if ($current !== null) {
                $current->nested++;

                return;
            }

            $this->tracer->start(Execution::COMMAND, $event->command, SpanKind::INTERNAL);
        });
    }

    public function finished(CommandFinished $event): void
    {
        if ($this->ignored($event->command)) {
            return;
        }

        $execution = $this->tracer->current();

        if ($execution === null) {
            return;
        }

        if ($execution->nested > 0) {
            $execution->nested--;

            return;
        }

        if ($execution->type !== Execution::COMMAND) {
            return;
        }

        $execution->root->setAttributes(['process.exit.code' => $event->exitCode]);

        if ($event->exitCode === 0) {
            $this->tracer->finish();

            return;
        }

        // The console kernel reports an uncaught exception after this event,
        // so keep the trace until then (or until the app terminates).
        $execution->fail("Exit code {$event->exitCode}");
        $this->tracer->finishAndLinger();
    }

    private function ignored(?string $command): bool
    {
        return $command === null || $command === '' || Str::is($this->ignore, $command);
    }
}
