<?php

use Illuminate\Auth\Events\Failed;
use Illuminate\Auth\Events\Login;
use Illuminate\Auth\Events\Logout;
use Illuminate\Auth\Events\OtherDeviceLogout;
use Illuminate\Foundation\Auth\User as PlainUser;
use Illuminate\Support\Facades\Notification;
use Siberfx\AuthenticationLogger\Models\AuthLogger;
use Siberfx\AuthenticationLogger\Notifications\FailedLogin;
use Siberfx\AuthenticationLogger\Notifications\NewDevice;
use Siberfx\AuthenticationLogger\Tests\Fixtures\CustomAuthLogger;
use Siberfx\AuthenticationLogger\Tests\Fixtures\CustomFailedLogin;

it('logs a successful login', function () {
    $user = $this->createUser();

    event(new Login('web', $user, false));

    $log = $user->authentications()->sole();

    expect($log->login_successful)->toBeTrue()
        ->and($log->ip_address)->toBe('127.0.0.1')
        ->and($log->login_at)->not->toBeNull()
        ->and($user->latestAuthentication->is($log))->toBeTrue();
});

it('logs a failed login and notifies the user', function () {
    Notification::fake();
    $user = $this->createUser();

    event(new Failed('web', $user, ['email' => $user->email]));

    expect($user->authentications()->sole()->login_successful)->toBeFalse();
    Notification::assertSentTo($user, FailedLogin::class);
});

it('ignores failed logins for unknown users', function () {
    event(new Failed('web', null, ['email' => 'nobody@example.com']));

    expect(AuthLogger::count())->toBe(0);
});

it('notifies about logins from a new device', function () {
    Notification::fake();
    config()->set('auth-logger.notifications.new-device.enabled', true);
    $user = $this->createUser(['created_at' => now()->subDay()]);

    event(new Login('web', $user, false));
    Notification::assertSentToTimes($user, NewDevice::class, 1);

    event(new Login('web', $user, false));
    Notification::assertSentToTimes($user, NewDevice::class, 1);
});

it('does not notify newly registered users', function () {
    Notification::fake();
    config()->set('auth-logger.notifications.new-device.enabled', true);
    $user = $this->createUser();

    event(new Login('web', $user, false));

    Notification::assertNothingSent();
});

it('records the logout time', function () {
    $user = $this->createUser();

    event(new Login('web', $user, false));
    event(new Logout('web', $user));

    expect($user->authentications()->sole()->logout_at)->not->toBeNull();
});

it('clears sessions on other devices', function () {
    $user = $this->createUser();
    $other = AuthLogger::factory()->for($user, 'authenticatable')->create(['login_at' => now()->subHour()]);

    event(new Login('web', $user, false));
    event(new OtherDeviceLogout('web', $user));

    expect($other->fresh())
        ->cleared_by_user->toBeTrue()
        ->logout_at->not->toBeNull()
        ->and($user->authentications()->first()->cleared_by_user)->toBeFalse();
});

it('exposes login history helpers', function () {
    $user = $this->createUser();
    $factory = AuthLogger::factory()->for($user, 'authenticatable');

    $factory->create(['ip_address' => '10.0.0.1', 'login_at' => now()->subDays(2)]);
    $factory->create(['ip_address' => '10.0.0.2', 'login_at' => now()->subDay()]);
    $factory->failed()->create(['ip_address' => '10.0.0.3', 'login_at' => now()]);

    expect($user->lastLoginIp())->toBe('10.0.0.3')
        ->and($user->lastSuccessfulLoginIp())->toBe('10.0.0.2')
        ->and($user->previousLoginIp())->toBe('10.0.0.1')
        ->and($user->lastSuccessfulLoginAt()->isYesterday())->toBeTrue();
});

it('prunes logs older than the configured days', function () {
    $user = $this->createUser();
    $factory = AuthLogger::factory()->for($user, 'authenticatable');
    $old = $factory->create(['login_at' => now()->subDays(61)]);
    $recent = $factory->create(['login_at' => now()->subDays(59)]);

    $this->artisan('model:prune', ['--model' => AuthLogger::class])->assertSuccessful();

    $this->assertModelMissing($old);
    $this->assertModelExists($recent);
});

it('renders the notification mails', function () {
    $user = $this->createUser();
    $log = AuthLogger::factory()->for($user, 'authenticatable')->create();

    foreach ([new NewDevice($log), new FailedLogin($log)] as $notification) {
        expect((string) $notification->toMail($user)->render())
            ->toContain($user->email)
            ->toContain($log->ip_address);
    }
});

it('only closes the open session on logout', function () {
    $user = $this->createUser();

    event(new Login('web', $user, false));
    event(new Logout('web', $user));
    $firstLogout = $user->authentications()->sole()->logout_at;

    $this->travel(5)->minutes();
    event(new Login('web', $user, false));
    event(new Logout('web', $user));

    expect($user->authentications()->count())->toBe(2)
        ->and($user->authentications()->reorder('login_at')->first()->logout_at)->toEqual($firstLogout);
});

it('ignores models without the trait', function () {
    $plain = new PlainUser;
    $plain->id = 1;

    event(new Login('web', $plain, false));
    event(new Failed('web', $plain, []));

    expect(AuthLogger::count())->toBe(0);
});

it('skips the failed login notification when disabled', function () {
    Notification::fake();
    config()->set('auth-logger.notifications.failed-login.enabled', false);
    $user = $this->createUser();

    event(new Failed('web', $user, []));

    expect($user->authentications()->failed()->count())->toBe(1);
    Notification::assertNothingSent();
});

it('leaves the location empty when geoip is unavailable', function () {
    config()->set('auth-logger.notifications.failed-login.location', true);
    $user = $this->createUser();

    event(new Failed('web', $user, []));

    expect($user->authentications()->sole()->location)->toBeNull();
});

it('uses the configured model and notification template', function () {
    Notification::fake();
    config()->set('auth-logger.model', CustomAuthLogger::class);
    config()->set('auth-logger.notifications.failed-login.template', CustomFailedLogin::class);
    $user = $this->createUser();

    event(new Failed('web', $user, []));

    expect($user->authentications()->sole())->toBeInstanceOf(CustomAuthLogger::class);
    Notification::assertSentTo($user, CustomFailedLogin::class);
});
