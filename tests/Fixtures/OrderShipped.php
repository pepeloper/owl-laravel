<?php

namespace Pepeloper\Owl\Tests\Fixtures;

use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

class OrderShipped extends Notification
{
    /**
     * @param  list<string>  $channels
     */
    public function __construct(private readonly array $channels) {}

    /**
     * @return list<string>
     */
    public function via(object $notifiable): array
    {
        return $this->channels;
    }

    public function toMail(object $notifiable): MailMessage
    {
        return (new MailMessage)->subject('Shipped')->line('Your order has shipped.');
    }
}
