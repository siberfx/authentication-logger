<?php

namespace Siberfx\AuthenticationLogger\Tests\Fixtures;

use RuntimeException;
use Siberfx\AuthenticationLogger\Notifications\FailedLogin;

class ExplodingNotification extends FailedLogin
{
    public function via(object $notifiable): array
    {
        throw new RuntimeException('Mail server unavailable');
    }
}
