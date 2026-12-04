<?php

use Illuminate\Auth\Events\Failed;
use Illuminate\Auth\Events\Login;
use Illuminate\Support\Facades\Event;
use Siberfx\AuthenticationLogger\AuthenticationLoggerServiceProvider;
use Siberfx\AuthenticationLogger\Listeners\LoginListener;

it('does not register disabled listeners', function () {
    config()->set('auth-logger.listeners.login', false);

    foreach (AuthenticationLoggerServiceProvider::LISTENERS as [$event]) {
        Event::forget($event);
    }

    (new AuthenticationLoggerServiceProvider($this->app))->boot();

    $user = $this->createUser();
    event(new Login('web', $user, false));

    expect($user->authentications()->count())->toBe(0)
        ->and(Event::getRawListeners()[Login::class] ?? [])->not->toContain(LoginListener::class)
        ->and(Event::hasListeners(Failed::class))->toBeTrue();
});
