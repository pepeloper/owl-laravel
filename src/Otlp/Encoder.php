<?php

namespace Pepeloper\Owl\Otlp;

use Pepeloper\Owl\Execution;
use Pepeloper\Owl\Owl;
use Pepeloper\Owl\Span;

/**
 * Builds an OTLP/HTTP JSON ExportTraceServiceRequest by hand.
 */
final class Encoder
{
    /**
     * @param  array<string, string|int|float|bool|null>  $resource
     */
    public function __construct(private readonly array $resource) {}

    /**
     * @return array<string, mixed>
     */
    public function payload(Execution $execution): array
    {
        $spans = [$this->span($execution->root)];

        foreach ($execution->children as $child) {
            $spans[] = $this->span($child);
        }

        return [
            'resourceSpans' => [[
                'resource' => ['attributes' => self::attributes($this->resource)],
                'scopeSpans' => [[
                    'scope' => ['name' => Owl::NAME, 'version' => Owl::VERSION],
                    'spans' => $spans,
                ]],
            ]],
        ];
    }

    public function json(Execution $execution): string
    {
        return json_encode(
            $this->payload($execution),
            JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR,
        );
    }

    /**
     * @return array<string, mixed>
     */
    private function span(Span $span): array
    {
        $encoded = [
            'traceId' => $span->traceId,
            'spanId' => $span->spanId,
        ];

        if ($span->parentSpanId !== null) {
            $encoded['parentSpanId'] = $span->parentSpanId;
        }

        $encoded += [
            'name' => $span->name,
            'kind' => $span->kind,
            'startTimeUnixNano' => (string) $span->start,
            'endTimeUnixNano' => (string) ($span->end ?? $span->start),
            'attributes' => self::attributes($span->attributes),
        ];

        if ($span->events !== []) {
            $encoded['events'] = array_map(fn (array $event) => [
                'timeUnixNano' => (string) $event['time'],
                'name' => $event['name'],
                'attributes' => self::attributes($event['attributes']),
            ], $span->events);
        }

        $encoded['status'] = array_filter([
            'code' => $span->statusCode,
            'message' => $span->statusMessage,
        ], fn ($value) => $value !== null);

        return $encoded;
    }

    /**
     * @param  array<string, string|int|float|bool|null>  $attributes
     * @return list<array{key: string, value: array<string, string|float|bool>}>
     */
    public static function attributes(array $attributes): array
    {
        $encoded = [];

        foreach ($attributes as $key => $value) {
            $typed = match (true) {
                is_bool($value) => ['boolValue' => $value],
                is_int($value) => ['intValue' => (string) $value],
                is_float($value) => ['doubleValue' => $value],
                is_string($value) => ['stringValue' => $value],
                default => null,
            };

            if ($typed !== null) {
                $encoded[] = ['key' => (string) $key, 'value' => $typed];
            }
        }

        return $encoded;
    }
}
