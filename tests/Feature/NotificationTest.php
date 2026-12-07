<?php

use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Route;
use Pepeloper\Owl\Tests\Fixtures\FailingChannel;
use Pepeloper\Owl\Tests\Fixtures\OrderShipped;
use Pepeloper\Owl\Tests\Fixtures\RecordingChannel;

beforeEach(function () {
    config(['mail.default' => 'array']);
});

it('records sent notifications per channel', function () {
    Route::get('/notify', function () {
        Notification::route('mail', 'pepe@example.com')
            ->notify(new OrderShipped(['mail', RecordingChannel::class]));

        return 'ok';
    });

    $this->get('/notify')->assertOk();

    $spans = $this->transport->childrenOf($this->transport->roots()[0]);
    $notifications = array_values(array_filter($spans, fn ($span) => $span['attrs']['owl.span.type'] === 'notification'));
    $mail = array_values(array_filter($spans, fn ($span) => $span['attrs']['owl.span.type'] === 'mail'));

    expect($notifications)->toHaveCount(2)
        ->and($notifications[0]['name'])->toBe('notification OrderShipped')
        ->and($notifications[0]['kind'])->toBe(1)
        ->and($notifications[0]['status'])->toBe(['code' => 0])
        ->and($notifications[0]['attrs'])->toBe([
            'owl.span.type' => 'notification',
            'owl.notification.class' => OrderShipped::class,
            'owl.notification.channel' => 'mail',
        ])
        ->and($notifications[1]['attrs']['owl.notification.channel'])->toBe(RecordingChannel::class);

    // The mail channel's message is its own span, named after the notification.
    expect($mail)->toHaveCount(1)
        ->and($mail[0]['name'])->toBe('mail OrderShipped')
        ->and($mail[0]['attrs']['owl.mail.class'])->toBe(OrderShipped::class);
});

it('marks failed notifications as errors', function () {
    Route::get('/notify-fail', function () {
        try {
            Notification::route('sms', '600000000')->notify(new OrderShipped([FailingChannel::class]));
        } catch (RuntimeException) {
            //
        }

        return 'ok';
    });

    $this->get('/notify-fail')->assertOk();

    $root = $this->transport->roots()[0];
    $span = $this->transport->childrenOf($root)[0];

    expect($span['name'])->toBe('notification OrderShipped')
        ->and($span['attrs'])->toMatchArray([
            'owl.notification.channel' => FailingChannel::class,
            'error.type' => RuntimeException::class,
        ])
        ->and($span['status'])->toBe(['code' => 2, 'message' => 'SMS gateway down'])
        ->and($root['status']['code'])->toBe(0);
});
