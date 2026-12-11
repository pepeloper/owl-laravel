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
    /** Buffered log records are shipped once this many are waiting. */
    private const LOG_BATCH_SIZE = 1000;

    /** The panel's OTLP request body limit, including the resource and scope. */
    private const MAX_LOG_BATCH_BYTES = 16 * 1024 * 1024;

    private ?Execution $current = null;

    /**
     * A finished execution waiting for a late exception report before it is
     * shipped (a failing Artisan command is reported after CommandFinished).
     */
    private ?Execution $lingering = null;

    /** @var WeakMap<Throwable, true> */
    private WeakMap $recorded;

    /** @var WeakMap<Throwable, true> */
    private WeakMap $unhandled;

    /** @var WeakMap<Throwable, Execution> The execution each recorded exception was attached to. */
    private WeakMap $owners;

    /** @var list<array<string, mixed>> OTLP log records waiting to be shipped. */
    private array $logs = [];

    private int $logBytes = 0;

    private ?int $logCapacity = null;

    /** True while Owl itself is shipping data (so its own logs are not recorded). */
    private bool $sending = false;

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
        private readonly int $maxLogs = 1000,
    ) {
        $this->recorded = new WeakMap;
        $this->unhandled = new WeakMap;
        $this->owners = new WeakMap;
    }

    public function current(): ?Execution
    {
        return $this->current;
    }

    public function lingering(): ?Execution
    {
        return $this->lingering;
    }

    public function now(): int
    {
        return $this->clock->now();
    }

    public function maxSpans(): int
    {
        return $this->maxSpans;
    }

    public function sending(): bool
    {
        return $this->sending;
    }

    /**
     * The execution a log record belongs to: the one its exception was
     * attached to, the one in flight, or one waiting for a late exception.
     */
    public function logExecution(?Throwable $e = null): ?Execution
    {
        if ($e !== null && isset($this->owners[$e])) {
            return $this->owners[$e];
        }

        return $this->current ?? $this->lingering;
    }

    /**
     * Buffer an OTLP log record until the next flush point.
     *
     * @param  array<string, mixed>  $record
     */
    public function recordLog(array $record, ?Execution $execution = null): void
    {
        if ($execution !== null && $execution->logs >= $this->maxLogs) {
            $execution->droppedLogs++;

            return;
        }

        // Budget for the empty envelope once, then include each record and its separating comma.
        $bytes = $this->guard(function () use ($record) {
            $this->logCapacity ??= self::MAX_LOG_BATCH_BYTES - strlen($this->encoder->logsJson([]));

            return $this->encoder->logRecordBytes($record);
        });

        if ($bytes === null || $bytes > $this->logCapacity) {
            if ($execution !== null) {
                $execution->droppedLogs++;
            }

            return;
        }

        if ($this->logs !== [] && $this->logBytes + 1 + $bytes > $this->logCapacity) {
            $this->flushLogs();
        }

        if ($execution !== null) {
            $execution->logs++;
        }

        $this->logBytes += $bytes + ($this->logs === [] ? 0 : 1);
        $this->logs[] = $record;

        if (count($this->logs) >= self::LOG_BATCH_SIZE) {
            $this->flushLogs();
        }
    }

    public function flushLogs(): void
    {
        if ($this->logs === []) {
            return;
        }

        $records = $this->logs;
        $this->logs = [];
        $this->logBytes = 0;

        $this->send(fn () => $this->encoder->logsJson($records), Transport::LOGS);
    }

    /**
     * @param  array<string, string|int|float|bool|null>  $attributes
     */
    public function start(string $type, string $name, int $kind, array $attributes = [], ?int $startTime = null): Execution
    {
        $this->flushLingering();
        $this->clock->resync();

        // Peak memory is reported per execution, also in long-lived workers.
        memory_reset_peak_usage();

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
     * Mark an exception as unhandled (escaping a request, job, command or task).
     */
    public function markUnhandled(Throwable $e): void
    {
        $this->unhandled[$e] = true;

        foreach ([$this->current, $this->lingering] as $execution) {
            if ($execution === null) {
                continue;
            }

            foreach ($execution->root->events as $index => $event) {
                if (
                    $event['name'] === 'exception'
                    && ($event['attributes']['exception.type'] ?? null) === $e::class
                    && ($event['attributes']['code.line.number'] ?? null) === $e->getLine()
                ) {
                    $execution->root->events[$index]['attributes']['owl.exception.handled'] = false;
                }
            }
        }
    }

    /**
     * Attach a reported exception to the current execution, or ship it as a
     * standalone trace when nothing is being traced.
     */
    public function recordException(Throwable $e, ?bool $handled = null): void
    {
        if ($handled === false) {
            $this->markUnhandled($e);
        }

        if (isset($this->recorded[$e])) {
            return;
        }

        $this->recorded[$e] = true;

        if ($this->current === null && $this->lingering !== null) {
            $isHandled = $handled ?? false;
            $this->addException($this->lingering, $e, $isHandled);
            $this->flushLingering();

            return;
        }

        $isHandled = $handled ?? ! isset($this->unhandled[$e]);

        if ($this->current !== null) {
            $this->addException($this->current, $e, $isHandled);

            return;
        }

        $execution = $this->start(Execution::EXCEPTION, $e::class, SpanKind::INTERNAL);
        $this->addException($execution, $e, $isHandled);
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

    private function addException(Execution $execution, Throwable $e, bool $handled): void
    {
        $this->owners[$e] = $execution;
        $execution->fail($e::class);

        if (count($execution->root->events) >= $this->maxEvents) {
            $execution->droppedEvents++;

            return;
        }

        $execution->root->addEvent('exception', $this->clock->now(), $this->exceptions->attributes($e, $handled));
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
        $execution->pendingSpans = [];
        $execution->job = null;
        $execution->task = null;

        $root->setAttributes([
            'owl.sample_rate' => $execution->sampleRate,
            'owl.memory.peak' => memory_get_peak_usage(true),
            'owl.spans.dropped' => $execution->droppedSpans > 0 ? $execution->droppedSpans : null,
            'owl.events.dropped' => $execution->droppedEvents > 0 ? $execution->droppedEvents : null,
            'owl.logs.dropped' => $execution->droppedLogs > 0 ? $execution->droppedLogs : null,
        ]);

        return $execution;
    }

    /**
     * Ship the execution (unless it was sampled out) and the buffered logs.
     */
    private function ship(Execution $execution): void
    {
        if ($execution->shouldShip()) {
            $this->send(fn () => $this->encoder->json($execution), Transport::TRACES);
        }

        $this->flushLogs();
    }

    /**
     * @param  Closure(): string  $json
     */
    private function send(Closure $json, string $signal): void
    {
        $this->sending = true;

        try {
            $this->guard(fn () => ($this->transport)()->send($json(), $signal));
        } finally {
            $this->sending = false;
        }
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
        $this->flushLogs();
    }
}
