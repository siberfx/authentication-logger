<?php

namespace Siberfx\AuthenticationLogger\Listeners;

use Illuminate\Auth\Events\OtherDeviceLogout;
use Illuminate\Database\Eloquent\Model;
use Siberfx\AuthenticationLogger\AuthenticationLogger;
use Siberfx\AuthenticationLogger\Support\DeviceContext;

readonly class OtherDeviceLogoutListener extends AuthenticationListener
{
    public function handle(OtherDeviceLogout $event): void
    {
        $user = $event->user;

        if (! AuthenticationLogger::tracks($user)) {
            return;
        }

        /** @var Model $user */
        $this->safely('other-device-logout', $user, function (DeviceContext $device) use ($user, $event): void {
            $cleared = AuthenticationLogger::transaction(function () use ($user, $device): int {
                $current = $user->authentications()
                    ->successful()
                    ->forDevice($device)
                    ->whereNull('logout_at')
                    ->first();

                return $user->authentications()
                    ->successful()
                    ->whereNull('logout_at')
                    ->when($current, fn ($query) => $query->whereKeyNot($current->getKey()))
                    ->reorder()
                    ->update([
                        'cleared_by_user' => true,
                        'logout_at' => now(),
                    ]);
            });

            AuthenticationLogger::logEvent('other-device-logout', [
                ...$this->userContext($user, $event->guard),
                ...$device->logContext(),
                'sessions_cleared' => $cleared,
            ]);
        });
    }
}
