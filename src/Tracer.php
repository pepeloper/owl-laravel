<?php

namespace Pepeloper\Owl;

use Closure;
use Pepeloper\Owl\Otlp\Encoder;
use Pepeloper\Owl\Transport\Transport;
use Throwable;
use WeakMap;

/**
 * Holds the execution being traced in this process (one at a time) and ships
 * it when it ends.
 */
final class Tracer
{
    private ?Execution $current = null;

    /**
     * A finished execution waiting for a late exception report before it is
     * shipped (a failing Artisan command is reported after CommandFinished).
     */
    private ?Execution $lingering = null;

    /** @var WeakMap<Throwable, true> */
    private WeakMap $recorded;

    /**
     * @param  Closure(): Transport  $transport
     */
    public function __construct(
        private readonly Clock $clock,
        private readonly Encoder $encoder,
        private readonly ExceptionFormatter $exceptions,
        private readonly Closure $transport,
        private readonly float $sampleRate = 1.0,
        private readonly int $maxSpans = 500,
        private readonly int $maxEvents = 100,
    ) {
        $this->recorded = new WeakMap;
    }

    public function current(): ?Execution
    {
        return $this->current;
    }

    public function now(): int
    {
        return $this->clock->now();
    }

    public function maxSpans(): int
    {
        return $this->maxSpans;
    }

    /**
     * @param  array<string, string|int|float|bool|null>  $attributes
     */
    public function start(string $type, string $name, int $kind, array $attributes = [], ?int $startTime = null): Execution
    {
        $this->flushLingering();
        $this->clock->resync();

        $root = new Span(Span::newTraceId(), Span::newSpanId(), null, $name, $kind, $startTime ?? $this->clock->now());
        $root->setAttributes(['owl.execution.type' => $type] + $attributes);

        return $this->current = new Execution($type, $root, $this->sample(), $this->sampleRate);
    }

    /**
     * End the current execution and ship it (unless it was sampled out).
     */
    public function finish(): void
    {
        if ($this->current === null) {
            return;
        }

        $execution = $this->close();

        $this->ship($execution);
    }

    /**
     * End the current execution but wait for a late exception report (or the
     * next flush point) before shipping it.
     */
    public function finishAndLinger(): void
    {
        if ($this->current === null) {
            return;
        }

        $this->flushLingering();
        $this->lingering = $this->close();
    }

    public function flushLingering(): void
    {
        if ($this->lingering !== null) {
            $execution = $this->lingering;
            $this->lingering = null;

            $this->ship($execution);
        }
    }

    /**
     * Forget the current execution without shipping it.
     */
    public function discard(): void
    {
        $this->current = null;
    }

    /**
     * Attach a reported exception to the current execution, or ship it as a
     * standalone trace when nothing is being traced.
     */
    public function recordException(Throwable $e): void
    {
        if (isset($this->recorded[$e])) {
            return;
        }

        $this->recorded[$e] = true;

        if ($this->current === null && $this->lingering !== null) {
            $this->addException($this->lingering, $e);
            $this->flushLingering();

            return;
        }

        if ($this->current !== null) {
            $this->addException($this->current, $e);

            return;
        }

        $execution = $this->start(Execution::EXCEPTION, $e::class, SpanKind::INTERNAL);
        $this->addException($execution, $e);
        $this->finish();
    }

    /**
     * Run a recorder callback without ever letting Owl break the host app.
     */
    public function guard(Closure $callback): mixed
    {
        try {
            return $callback();
        } catch (Throwable) {
            return null;
        }
    }

    private function addException(Execution $execution, Throwable $e): void
    {
        $execution->fail($e::class);

        if (count($execution->root->events) >= $this->maxEvents) {
            $execution->droppedEvents++;

            return;
        }

        $execution->root->addEvent('exception', $this->clock->now(), $this->exceptions->attributes($e));
    }

    private function close(): Execution
    {
        $execution = $this->current;
        $this->current = null;

        $root = $execution->root;
        $root->end ??= $this->clock->now();

        // Outgoing requests that never got a response or failure event.
        $execution->children = array_values(array_filter($execution->children, fn (Span $span) => $span->end !== null));
        $execution->pendingRequests = [];
        $execution->job = null;

        $root->setAttributes([
            'owl.sample_rate' => $execution->sampleRate,
            'owl.spans.dropped' => $execution->droppedSpans > 0 ? $execution->droppedSpans : null,
            'owl.events.dropped' => $execution->droppedEvents > 0 ? $execution->droppedEvents : null,
        ]);

        return $execution;
    }

    private function ship(Execution $execution): void
    {
        if (! $execution->shouldShip()) {
            return;
        }

        $this->guard(fn () => ($this->transport)()->send($this->encoder->json($execution)));
    }

    private function sample(): bool
    {
        if ($this->sampleRate >= 1) {
            return true;
        }

        return $this->sampleRate > 0 && mt_rand() / mt_getrandmax() < $this->sampleRate;
    }

    public function __destruct()
    {
        $this->flushLingering();
    }
}
