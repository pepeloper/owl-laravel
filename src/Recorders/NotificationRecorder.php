<?php

namespace Pepeloper\Owl\Recorders;

use Illuminate\Notifications\Events\NotificationFailed;
use Illuminate\Notifications\Events\NotificationSending;
use Illuminate\Notifications\Events\NotificationSent;
use Pepeloper\Owl\Span;
use Pepeloper\Owl\SpanKind;
use Pepeloper\Owl\Tracer;
use Throwable;

final class NotificationRecorder
{
    public function __construct(private readonly Tracer $tracer) {}

    public function sending(NotificationSending $event): void
    {
        $execution = $this->tracer->current();

        if ($execution === null) {
            return;
        }

        $this->tracer->guard(function () use ($execution, $event) {
            $class = $event->notification::class;

            $span = $execution->child('notification '.class_basename($class), SpanKind::INTERNAL, $this->tracer->now(), $this->tracer->maxSpans());

            $span?->setAttributes([
                'owl.span.type' => 'notification',
                'owl.notification.class' => $class,
                'owl.notification.channel' => self::channel($event->channel),
            ]);

            $execution->hold(self::key($event->notification, $event->channel), $span);
        });
    }

    public function sent(NotificationSent $event): void
    {
        $this->complete($event->notification, $event->channel, fn () => null);
    }

    public function failed(NotificationFailed $event): void
    {
        $this->complete($event->notification, $event->channel, function (Span $span) use ($event) {
            $exception = is_array($event->data) ? ($event->data['exception'] ?? null) : null;

            if ($exception instanceof Throwable) {
                $span->setAttributes(['error.type' => $exception::class]);
                $span->setError($exception->getMessage());

                return;
            }

            $span->setError('Notification failed');
        });
    }

    /**
     * @param  callable(Span): void  $callback
     */
    private function complete(object $notification, mixed $channel, callable $callback): void
    {
        $execution = $this->tracer->current();

        if ($execution === null) {
            return;
        }

        $this->tracer->guard(function () use ($execution, $notification, $channel, $callback) {
            $span = $execution->release(self::key($notification, $channel));

            if ($span === null) {
                return;
            }

            $span->end = $this->tracer->now();
            $callback($span);
        });
    }

    private static function channel(mixed $channel): ?string
    {
        return match (true) {
            is_string($channel) && $channel !== '' => $channel,
            is_object($channel) => $channel::class,
            default => null,
        };
    }

    private static function key(object $notification, mixed $channel): string
    {
        return 'notification '.spl_object_id($notification).' '.self::channel($channel);
    }
}
