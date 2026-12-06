<?php

namespace Pepeloper\Owl;

final class Span
{
    /** @var array<string, string|int|float|bool> */
    public array $attributes = [];

    /** @var list<array{name: string, time: int, attributes: array<string, string|int|float|bool>}> */
    public array $events = [];

    public int $statusCode = StatusCode::UNSET;

    public ?string $statusMessage = null;

    public ?int $end = null;

    public function __construct(
        public readonly string $traceId,
        public readonly string $spanId,
        public readonly ?string $parentSpanId,
        public string $name,
        public readonly int $kind,
        public int $start,
    ) {}

    /**
     * @param  array<string, string|int|float|bool|null>  $attributes
     */
    public function setAttributes(array $attributes): self
    {
        foreach ($attributes as $key => $value) {
            if ($value !== null) {
                $this->attributes[$key] = $value;
            }
        }

        return $this;
    }

    /**
     * @param  array<string, string|int|float|bool|null>  $attributes
     */
    public function addEvent(string $name, int $time, array $attributes = []): void
    {
        $this->events[] = [
            'name' => $name,
            'time' => $time,
            'attributes' => array_filter($attributes, fn ($value) => $value !== null),
        ];
    }

    public function setError(?string $message = null): void
    {
        $this->statusCode = StatusCode::ERROR;
        $this->statusMessage ??= $message;
    }

    public static function newTraceId(): string
    {
        return bin2hex(random_bytes(16));
    }

    public static function newSpanId(): string
    {
        return bin2hex(random_bytes(8));
    }
}
