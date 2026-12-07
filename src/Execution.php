<?php

namespace Pepeloper\Owl;

/**
 * One request, job or command: a root span plus its (capped) child spans.
 */
final class Execution
{
    public const REQUEST = 'request';

    public const JOB = 'job';

    public const COMMAND = 'command';

    public const SCHEDULED_TASK = 'scheduled_task';

    public const EXCEPTION = 'exception';

    /** @var list<Span> */
    public array $children = [];

    public int $droppedSpans = 0;

    public int $droppedEvents = 0;

    /** Log records recorded for this execution. */
    public int $logs = 0;

    public int $droppedLogs = 0;

    public bool $failed = false;

    /** Nested executions (Artisan::call, sync jobs...) that belong to this one. */
    public int $nested = 0;

    /** The queue job instance this execution belongs to, if any. */
    public ?object $job = null;

    /** The scheduled task event this execution belongs to, if any. */
    public ?object $task = null;

    /** @var array<int, array{key: string, span: Span}> In-flight outgoing HTTP requests. */
    public array $pendingRequests = [];

    /** @var array<string, list<Span|null>> In-flight cache, mail and notification spans by key (null when the span cap dropped them). */
    public array $pendingSpans = [];

    public function __construct(
        public readonly string $type,
        public readonly Span $root,
        public readonly bool $sampled,
        public readonly float $sampleRate,
    ) {}

    public function child(string $name, int $kind, int $start, int $maxSpans): ?Span
    {
        if (count($this->children) >= $maxSpans) {
            $this->droppedSpans++;

            return null;
        }

        return $this->children[] = new Span(
            $this->root->traceId,
            Span::newSpanId(),
            $this->root->spanId,
            $name,
            $kind,
            $start,
        );
    }

    /**
     * Keep a span open until its end event arrives.
     */
    public function hold(string $key, ?Span $span): void
    {
        $this->pendingSpans[$key][] = $span;
    }

    public function holding(string $key): bool
    {
        return ($this->pendingSpans[$key] ?? []) !== [];
    }

    /**
     * The most recent open span for the key (null when there is none or the
     * span cap dropped it).
     */
    public function release(string $key): ?Span
    {
        if (! $this->holding($key)) {
            return null;
        }

        $span = array_pop($this->pendingSpans[$key]);

        if ($this->pendingSpans[$key] === []) {
            unset($this->pendingSpans[$key]);
        }

        return $span;
    }

    public function fail(?string $message = null): void
    {
        $this->failed = true;
        $this->root->setError($message);
    }

    public function shouldShip(): bool
    {
        return $this->sampled || $this->failed;
    }
}
