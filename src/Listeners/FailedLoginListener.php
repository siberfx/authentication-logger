<?php

namespace Siberfx\AuthenticationLogger\Listeners;

use Illuminate\Auth\Events\Failed;
use Illuminate\Database\Eloquent\Model;
use Psr\Log\LogLevel;
use Siberfx\AuthenticationLogger\AuthenticationLogger;
use Siberfx\AuthenticationLogger\Models\AuthLogger;
use Siberfx\AuthenticationLogger\Notifications\FailedLogin;
use Siberfx\AuthenticationLogger\Support\DeviceContext;
use Siberfx\AuthenticationLogger\Support\SecurityMonitor;

readonly class FailedLoginListener extends AuthenticationListener
{
    public function handle(Failed $event): void
    {
        $user = AuthenticationLogger::tracks($event->user) ? $event->user : null;

        // Unknown accounts and models without the trait get no database row, but still
        // count towards brute-force detection for their IP address and are logged.
        if ($user === null) {
            $this->safely('failed', null, fn (DeviceContext $device) => $this->recordUnknownAccount($event, $device));

            return;
        }

        /** @var Model $user */
        $this->safely('failed', $user, function (DeviceContext $device) use ($user, $event): void {
            $bruteForce = SecurityMonitor::recordFailedAttempt($user, $device);
            $location = AuthenticationLogger::location($device->rawIp, 'failed-login');

            /** @var AuthLogger $log */
            $log = AuthenticationLogger::transaction(fn () => $user->authentications()->create([
                'ip_address' => $device->ip,
                'user_agent' => $device->userAgent,
                'device_fingerprint' => $device->fingerprint,
                'login_at' => now(),
                'login_successful' => false,
                'suspicious' => $bruteForce['suspicious'],
                'location' => $location,
            ]));

            $context = [
                ...$this->userContext($user, $event->guard),
                ...$device->logContext(),
                'log_id' => $log->getKey(),
                'suspicious' => $bruteForce['suspicious'],
            ];

            AuthenticationLogger::logEvent('failed', $context);

            if ($bruteForce['first_detection']) {
                AuthenticationLogger::logEvent('brute_force_detected', [
                    ...$context,
                    'ip_attempts' => $bruteForce['ip_attempts'],
                    'user_attempts' => $bruteForce['user_attempts'],
                ], LogLevel::CRITICAL);
            }

            if (! config('auth-logger.notifications.failed-login.enabled')) {
                return;
            }

            if ($bruteForce['suspicious'] && config('auth-logger.security.brute_force.skip_notification', true)) {
                AuthenticationLogger::logEvent('notification_suppressed', [...$context, 'reason' => 'brute_force'], LogLevel::WARNING);

                return;
            }

            if (! SecurityMonitor::allowFailedLoginNotification($user)) {
                AuthenticationLogger::logEvent('notification_suppressed', [...$context, 'reason' => 'rate_limit'], LogLevel::WARNING);

                return;
            }

            AuthenticationLogger::notify($user, 'failed-login', $log, FailedLogin::class, $context);
        });
    }

    private function recordUnknownAccount(Failed $event, DeviceContext $device): void
    {
        $bruteForce = SecurityMonitor::recordFailedAttempt(null, $device);

        $context = [
            'guard' => $event->guard,
            'known_user' => false,
            ...$device->logContext(),
            'suspicious' => $bruteForce['suspicious'],
        ];

        AuthenticationLogger::logEvent('failed', $context);

        if ($bruteForce['first_detection']) {
            AuthenticationLogger::logEvent('brute_force_detected', [
                ...$context,
                'ip_attempts' => $bruteForce['ip_attempts'],
            ], LogLevel::CRITICAL);
        }
    }
}
