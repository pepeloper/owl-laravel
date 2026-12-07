<?php

namespace Pepeloper\Owl\Recorders;

use Illuminate\Cache\Events\CacheEvent;
use Illuminate\Cache\Events\CacheHit;
use Illuminate\Cache\Events\CacheMissed;
use Illuminate\Cache\Events\ForgettingKey;
use Illuminate\Cache\Events\KeyForgetFailed;
use Illuminate\Cache\Events\KeyForgotten;
use Illuminate\Cache\Events\KeyWriteFailed;
use Illuminate\Cache\Events\KeyWritten;
use Illuminate\Cache\Events\RetrievingKey;
use Illuminate\Cache\Events\WritingKey;
use Pepeloper\Owl\SpanKind;
use Pepeloper\Owl\Tracer;

final class CacheRecorder
{
    private const MAX_KEY_LENGTH = 1_000;

    public function __construct(private readonly Tracer $tracer) {}

    public function retrieving(RetrievingKey $event): void
    {
        $this->start($event, 'read');
    }

    public function writing(WritingKey $event): void
    {
        $this->start($event, 'write');
    }

    public function forgetting(ForgettingKey $event): void
    {
        $this->start($event, 'delete');
    }

    public function hit(CacheHit $event): void
    {
        $this->end($event, 'read', 'hit');
    }

    public function missed(CacheMissed $event): void
    {
        $this->end($event, 'read', 'miss');
    }

    public function written(KeyWritten $event): void
    {
        $this->end($event, 'write', 'write');
    }

    public function writeFailed(KeyWriteFailed $event): void
    {
        $this->end($event, 'write', 'write_failed');
    }

    public function forgotten(KeyForgotten $event): void
    {
        $this->end($event, 'delete', 'delete');
    }

    public function forgetFailed(KeyForgetFailed $event): void
    {
        $this->end($event, 'delete', 'delete_failed');
    }

    private function start(CacheEvent $event, string $operation): void
    {
        $execution = $this->tracer->current();

        if ($execution === null || self::ignored($event)) {
            return;
        }

        $this->tracer->guard(function () use ($execution, $event, $operation) {
            $span = $execution->child("cache {$operation}", SpanKind::CLIENT, $this->tracer->now(), $this->tracer->maxSpans());

            $execution->hold(self::key($event, $operation), $span);
        });
    }

    private function end(CacheEvent $event, string $operation, string $outcome): void
    {
        $execution = $this->tracer->current();

        if ($execution === null || self::ignored($event)) {
            return;
        }

        $this->tracer->guard(function () use ($execution, $event, $operation, $outcome) {
            $key = self::key($event, $operation);
            $now = $this->tracer->now();

            // many() and putMany() don't fire a start event for each key.
            $span = $execution->holding($key)
                ? $execution->release($key)
                : $execution->child("cache {$outcome}", SpanKind::CLIENT, $now, $this->tracer->maxSpans());

            if ($span === null) {
                return;
            }

            $span->name = "cache {$outcome}";
            $span->end = $now;
            $span->setAttributes([
                'owl.span.type' => 'cache',
                'owl.cache.event' => $outcome,
                'owl.cache.key' => mb_strcut((string) $event->key, 0, self::MAX_KEY_LENGTH, 'UTF-8'),
                'owl.cache.store' => is_string($event->storeName) && $event->storeName !== '' ? $event->storeName : null,
            ]);

            if (str_ends_with($outcome, '_failed')) {
                $span->setError("Cache {$operation} failed");
            }
        });
    }

    /**
     * Keys the framework uses for its own bookkeeping (queue restarts,
     * scheduler mutexes, maintenance mode...).
     */
    private static function ignored(CacheEvent $event): bool
    {
        return str_starts_with((string) $event->key, 'illuminate:');
    }

    private static function key(CacheEvent $event, string $operation): string
    {
        return "cache {$operation} {$event->storeName} {$event->key}";
    }
}
