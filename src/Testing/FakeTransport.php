<?php

namespace Pepeloper\Owl\Testing;

use Pepeloper\Owl\Transport\Transport;

/**
 * Records payloads instead of sending them.
 */
final class FakeTransport implements Transport
{
    /** @var list<array<string, mixed>> Trace payloads. */
    public array $payloads = [];

    /** @var list<array<string, mixed>> Log payloads. */
    public array $logPayloads = [];

    public function send(string $json, string $signal = self::TRACES): void
    {
        $payload = json_decode($json, true, flags: JSON_THROW_ON_ERROR);

        if ($signal === self::LOGS) {
            $this->logPayloads[] = $payload;
        } else {
            $this->payloads[] = $payload;
        }
    }

    /**
     * Every log record shipped so far, flattened, with attributes decoded to
     * a key => value map for easy assertions.
     *
     * @return list<array<string, mixed>>
     */
    public function logs(): array
    {
        $records = [];

        foreach ($this->logPayloads as $payload) {
            foreach ($payload['resourceLogs'] as $resourceLogs) {
                foreach ($resourceLogs['scopeLogs'] as $scopeLogs) {
                    foreach ($scopeLogs['logRecords'] as $record) {
                        $record['attrs'] = self::decode($record['attributes'] ?? []);

                        $records[] = $record;
                    }
                }
            }
        }

        return $records;
    }

    /**
     * Every span shipped so far, flattened, with attributes decoded to a
     * key => value map for easy assertions.
     *
     * @return list<array<string, mixed>>
     */
    public function spans(): array
    {
        $spans = [];

        foreach ($this->payloads as $payload) {
            foreach ($payload['resourceSpans'] as $resourceSpans) {
                foreach ($resourceSpans['scopeSpans'] as $scopeSpans) {
                    foreach ($scopeSpans['spans'] as $span) {
                        $span['attrs'] = self::decode($span['attributes']);
                        $span['events'] = array_map(function (array $event) {
                            $event['attrs'] = self::decode($event['attributes']);

                            return $event;
                        }, $span['events'] ?? []);

                        $spans[] = $span;
                    }
                }
            }
        }

        return $spans;
    }

    /**
     * Root spans (one per shipped execution).
     *
     * @return list<array<string, mixed>>
     */
    public function roots(): array
    {
        return array_values(array_filter($this->spans(), fn (array $span) => ! isset($span['parentSpanId'])));
    }

    /**
     * Children of the given root span.
     *
     * @param  array<string, mixed>  $root
     * @return list<array<string, mixed>>
     */
    public function childrenOf(array $root): array
    {
        return array_values(array_filter(
            $this->spans(),
            fn (array $span) => ($span['parentSpanId'] ?? null) === $root['spanId'],
        ));
    }

    /**
     * @param  list<array{key: string, value: array<string, mixed>}>  $attributes
     * @return array<string, mixed>
     */
    public static function decode(array $attributes): array
    {
        $decoded = [];

        foreach ($attributes as $attribute) {
            $value = $attribute['value'];

            $decoded[$attribute['key']] = match (true) {
                array_key_exists('intValue', $value) => (int) $value['intValue'],
                array_key_exists('doubleValue', $value) => (float) $value['doubleValue'],
                array_key_exists('boolValue', $value) => (bool) $value['boolValue'],
                default => $value['stringValue'] ?? null,
            };
        }

        return $decoded;
    }
}
