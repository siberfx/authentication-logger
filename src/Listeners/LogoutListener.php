<?php

namespace Siberfx\AuthenticationLogger\Listeners;

use Illuminate\Auth\Events\Logout;
use Illuminate\Database\Eloquent\Model;
use Psr\Log\LogLevel;
use Siberfx\AuthenticationLogger\AuthenticationLogger;
use Siberfx\AuthenticationLogger\Models\AuthLogger;
use Siberfx\AuthenticationLogger\Support\DeviceContext;

readonly class LogoutListener extends AuthenticationListener
{
    public function handle(Logout $event): void
    {
        $user = $event->user;

        if (! AuthenticationLogger::tracks($user)) {
            return;
        }

        /** @var Model $user */
        $this->safely('logout', $user, function (DeviceContext $device) use ($user, $event): void {
            /** @var AuthLogger|null $log */
            $log = AuthenticationLogger::transaction(function () use ($user, $device): ?AuthLogger {
                $log = $user->authentications()
                    ->successful()
                    ->forDevice($device)
                    ->whereNull('logout_at')
                    ->first();

                if ($log === null) {
                    if (! config('auth-logger.logout.create_if_missing', false)) {
                        return null;
                    }

                    $log = $user->authentications()->make([
                        'ip_address' => $device->ip,
                        'user_agent' => $device->userAgent,
                        'device_fingerprint' => $device->fingerprint,
                        'login_successful' => false,
                    ]);
                }

                $log->logout_at = now();
                $log->save();

                return $log;
            });

            $context = [
                ...$this->userContext($user, $event->guard),
                ...$device->logContext(),
                'log_id' => $log?->getKey(),
            ];

            if ($log === null) {
                AuthenticationLogger::logEvent('logout_without_session', $context, LogLevel::NOTICE);

                return;
            }

            AuthenticationLogger::logEvent('logout', $context);
        });
    }
}
