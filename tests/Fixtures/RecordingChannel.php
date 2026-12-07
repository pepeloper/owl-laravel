<?php

namespace Pepeloper\Owl\Tests\Fixtures;

use Illuminate\Notifications\Notification;

class RecordingChannel
{
    public function send(object $notifiable, Notification $notification): void
    {
        //
    }
}
