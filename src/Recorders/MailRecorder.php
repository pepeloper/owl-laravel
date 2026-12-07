<?php

namespace Pepeloper\Owl\Recorders;

use Illuminate\Mail\Events\MessageSending;
use Illuminate\Mail\Events\MessageSent;
use Pepeloper\Owl\SpanKind;
use Pepeloper\Owl\Tracer;

final class MailRecorder
{
    public function __construct(private readonly Tracer $tracer) {}

    public function sending(MessageSending $event): void
    {
        $execution = $this->tracer->current();

        if ($execution === null) {
            return;
        }

        $this->tracer->guard(function () use ($execution, $event) {
            $class = self::mailClass($event->data);

            $span = $execution->child('mail '.class_basename($class), SpanKind::CLIENT, $this->tracer->now(), $this->tracer->maxSpans());

            $span?->setAttributes([
                'owl.span.type' => 'mail',
                'owl.mail.class' => $class,
                'owl.mail.mailer' => self::mailer($event->data),
            ]);

            $execution->hold(self::key($event->data), $span);
        });
    }

    public function sent(MessageSent $event): void
    {
        $execution = $this->tracer->current();

        if ($execution === null) {
            return;
        }

        $this->tracer->guard(function () use ($execution, $event) {
            $span = $execution->release(self::key($event->data));

            if ($span !== null) {
                $span->end = $this->tracer->now();
            }
        });
    }

    /**
     * The mailable class, or the notification class for mail notifications.
     *
     * @param  array<string, mixed>  $data
     */
    private static function mailClass(array $data): string
    {
        foreach (['__laravel_mailable', '__laravel_notification'] as $key) {
            if (is_string($data[$key] ?? null) && $data[$key] !== '') {
                return $data[$key];
            }
        }

        return 'unknown';
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private static function mailer(array $data): ?string
    {
        return is_string($data['mailer'] ?? null) && $data['mailer'] !== '' ? $data['mailer'] : null;
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private static function key(array $data): string
    {
        return 'mail '.self::mailer($data).' '.self::mailClass($data);
    }
}
