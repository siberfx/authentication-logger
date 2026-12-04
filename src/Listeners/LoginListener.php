<?php

namespace Siberfx\AuthenticationLogger\Listeners;

use Illuminate\Auth\Events\Login;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Date;
use Psr\Log\LogLevel;
use Siberfx\AuthenticationLogger\AuthenticationLogger;
use Siberfx\AuthenticationLogger\Models\AuthLogger;
use Siberfx\AuthenticationLogger\Notifications\NewDevice;
use Siberfx\AuthenticationLogger\Support\DeviceContext;
use Siberfx\AuthenticationLogger\Support\SecurityMonitor;

readonly class LoginListener extends AuthenticationListener
{
    public function handle(Login $event): void
    {
        $user = $event->user;

        if (! AuthenticationLogger::tracks($user)) {
            return;
        }

        /** @var Model $user */
        $this->safely('login', $user, function (DeviceContext $device) use ($user, $event): void {
            $now = now();
            $location = AuthenticationLogger::location($device->rawIp, 'new-device');
            $travel = SecurityMonitor::detectImpossibleTravel($user, $location, $now);

            /** @var array{0: AuthLogger, 1: bool, 2: bool} $result */
            $result = AuthenticationLogger::transaction(function () use ($user, $event, $device, $location, $travel, $now): array {
                $known = $user->authentications()->successful()->forDevice($device)->exists();
                $similar = ! $known && SecurityMonitor::isSimilarDevice($user, $device);

                $log = $user->authentications()->create([
                    'ip_address' => $device->ip,
                    'user_agent' => $device->userAgent,
                    'device_fingerprint' => $device->fingerprint,
                    'login_at' => $now,
                    'login_successful' => true,
                    'remembered' => (bool) $event->remember,
                    'suspicious' => $travel !== null,
                    'location' => $location,
                ]);

                return [$log, $known, $similar];
            });

            [$log, $known, $similar] = $result;

            $context = [
                ...$this->userContext($user, $event->guard),
                ...$device->logContext(),
                'log_id' => $log->getKey(),
                'remembered' => (bool) $event->remember,
                'new_device' => ! $known && ! $similar,
                'location' => $log->city || $log->country ? trim("{$log->city}, {$log->country}", ', ') : null,
            ];

            AuthenticationLogger::logEvent('login', $context);

            if ($similar) {
                AuthenticationLogger::logEvent('similar_device', $context, LogLevel::WARNING);
            }

            if ($travel !== null) {
                AuthenticationLogger::logEvent('impossible_travel', [...$context, ...$travel], LogLevel::CRITICAL);
            }

            if ($known || $similar || $this->isNewlyRegistered($user) || ! config('auth-logger.notifications.new-device.enabled')) {
                return;
            }

            AuthenticationLogger::notify($user, 'new-device', $log, NewDevice::class, $context);
        });
    }

    /**
     * A user who registered within the last minute is logging in for the first time,
     * so there is no "other" device to warn them about.
     */
    private function isNewlyRegistered(Model $user): bool
    {
        $createdAt = $user->usesTimestamps() ? $user->getAttribute($user->getCreatedAtColumn()) : null;

        return $createdAt !== null && Date::parse($createdAt)->isAfter(now()->subMinute());
    }
}
