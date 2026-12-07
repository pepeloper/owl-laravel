<?php

namespace Pepeloper\Owl\Recorders;

use Illuminate\Log\Events\MessageLogged;
use Pepeloper\Owl\ExceptionFormatter;
use Pepeloper\Owl\Otlp\Encoder;
use Pepeloper\Owl\Tracer;
use Stringable;
use Throwable;

/**
 * Turns Laravel log messages into OTLP log records linked to the execution
 * they happened in.
 */
final class LogRecorder
{
    private const MAX_BODY_LENGTH = 8_192;

    private const MAX_CONTEXT_LENGTH = 8_192;

    private const JSON_FLAGS = JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE | JSON_PARTIAL_OUTPUT_ON_ERROR;

    /** OpenTelemetry severity numbers for each PSR-3 level. */
    public const SEVERITIES = [
        'debug' => 5,
        'info' => 9,
        'notice' => 10,
        'warning' => 13,
        'error' => 17,
        'critical' => 18,
        'alert' => 19,
        'emergency' => 21,
    ];

    private readonly int $minSeverity;

    /** True while a record is being built, so logs it causes are skipped. */
    private bool $recording = false;

    public function __construct(
        private readonly Tracer $tracer,
        private readonly ExceptionFormatter $exceptions,
        string $level = 'debug',
    ) {
        $this->minSeverity = self::SEVERITIES[strtolower($level)] ?? self::SEVERITIES['debug'];
    }

    public function __invoke(MessageLogged $event): void
    {
        // Owl's own logs (a failing transport...) are never recorded.
        if ($this->recording || $this->tracer->sending()) {
            return;
        }

        $level = is_string($event->level) ? strtolower($event->level) : null;
        $severity = self::SEVERITIES[$level] ?? null;

        if ($severity === null || $severity < $this->minSeverity) {
            return;
        }

        $this->recording = true;

        try {
            $this->tracer->guard(fn () => $this->record($event, $level, $severity));
        } finally {
            $this->recording = false;
        }
    }

    private function record(MessageLogged $event, string $level, int $severity): void
    {
        $context = $event->context;
        $exception = ($context['exception'] ?? null) instanceof Throwable ? $context['exception'] : null;
        unset($context['exception']);

        $message = is_string($event->message) || $event->message instanceof Stringable ? (string) $event->message : '';
        $exceptionMessage = $exception !== null ? $this->exceptions->message($exception) : null;

        // An exception report logs its raw message: use Owl's (QueryException without bindings).
        if ($exception !== null && $message === $exception->getMessage()) {
            $message = $exceptionMessage;
        }

        $execution = $this->tracer->logExecution($exception);
        $now = $this->tracer->now();

        $this->tracer->recordLog([
            'timeUnixNano' => (string) $now,
            'observedTimeUnixNano' => (string) $now,
            'severityNumber' => $severity,
            'severityText' => strtoupper($level),
            'body' => ['stringValue' => self::cut($message, self::MAX_BODY_LENGTH)],
            'attributes' => Encoder::attributes([
                'owl.log.context' => self::context($context),
                'exception.type' => $exception !== null ? $exception::class : null,
                'exception.message' => $exceptionMessage !== null ? self::cut($exceptionMessage, self::MAX_BODY_LENGTH) : null,
                'log.channel' => self::channel($event),
            ]),
            'traceId' => $execution?->root->traceId ?? '',
            'spanId' => $execution?->root->spanId ?? '',
        ], $execution);
    }

    /**
     * The context as a JSON object of at most 8 KB. Keys that don't fit are
     * dropped whole, so the result is always valid JSON.
     *
     * @param  array<array-key, mixed>  $context
     */
    private static function context(array $context): ?string
    {
        $entries = [];
        $length = 2;

        foreach ($context as $key => $value) {
            try {
                $encoded = json_encode($value, self::JSON_FLAGS);
            } catch (Throwable) {
                continue;
            }

            if (! is_string($encoded)) {
                continue;
            }

            // '"key":value', plus the comma before it.
            $entry = json_encode((string) $key, self::JSON_FLAGS).':'.$encoded;
            $added = strlen($entry) + ($entries === [] ? 0 : 1);

            if ($length + $added > self::MAX_CONTEXT_LENGTH) {
                continue;
            }

            $entries[] = $entry;
            $length += $added;
        }

        return $entries === [] ? null : '{'.implode(',', $entries).'}';
    }

    /**
     * Laravel's MessageLogged doesn't carry the channel today; use it if a
     * future version does.
     */
    private static function channel(MessageLogged $event): ?string
    {
        $channel = property_exists($event, 'channel') ? $event->channel : null;

        return is_string($channel) && $channel !== '' ? $channel : null;
    }

    private static function cut(string $value, int $length): string
    {
        return strlen($value) > $length ? mb_strcut($value, 0, $length, 'UTF-8') : $value;
    }
}
