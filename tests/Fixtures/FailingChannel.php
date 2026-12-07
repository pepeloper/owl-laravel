<?php

namespace Pepeloper\Owl\Tests\Fixtures;

use Illuminate\Notifications\Notification;
use RuntimeException;

class FailingChannel
{
    public function send(object $notifiable, Notification $notification): void
    {
        throw new RuntimeException('SMS gateway down');
    }
}
