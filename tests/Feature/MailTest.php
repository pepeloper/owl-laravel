<?php

use Illuminate\Mail\Events\MessageSending;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Route;
use Pepeloper\Owl\Tests\Fixtures\WelcomeMail;

beforeEach(function () {
    config(['mail.default' => 'array']);
});

it('records sent mailables as child spans', function () {
    Route::get('/welcome', function () {
        Mail::to('pepe@example.com')->send(new WelcomeMail);

        return 'ok';
    });

    $this->get('/welcome')->assertOk();

    $spans = $this->transport->childrenOf($this->transport->roots()[0]);

    expect($spans)->toHaveCount(1);

    $span = $spans[0];
    expect($span['name'])->toBe('mail WelcomeMail')
        ->and($span['kind'])->toBe(3)
        ->and($span['status'])->toBe(['code' => 0])
        ->and($span['attrs'])->toBe([
            'owl.span.type' => 'mail',
            'owl.mail.class' => WelcomeMail::class,
            'owl.mail.mailer' => 'array',
        ])
        ->and((int) $span['endTimeUnixNano'])->toBeGreaterThanOrEqual((int) $span['startTimeUnixNano']);
});

it('records raw mail with an unknown class', function () {
    Route::get('/raw', function () {
        Mail::raw('Hi', fn ($message) => $message->to('pepe@example.com'));

        return 'ok';
    });

    $this->get('/raw')->assertOk();

    $span = $this->transport->childrenOf($this->transport->roots()[0])[0];

    expect($span['name'])->toBe('mail unknown')
        ->and($span['attrs']['owl.mail.class'])->toBe('unknown')
        ->and($span['attrs']['owl.mail.mailer'])->toBe('array');
});

it('drops mail that a listener cancelled', function () {
    Event::listen(MessageSending::class, fn () => false);

    Route::get('/cancelled', function () {
        Mail::to('pepe@example.com')->send(new WelcomeMail);

        return 'ok';
    });

    $this->get('/cancelled')->assertOk();

    expect($this->transport->childrenOf($this->transport->roots()[0]))->toBeEmpty();
});
