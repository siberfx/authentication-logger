<?php

namespace Siberfx\AuthenticationLogger\Listeners;

use Closure;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Psr\Log\LogLevel;
use Siberfx\AuthenticationLogger\AuthenticationLogger;
use Siberfx\AuthenticationLogger\Support\DeviceContext;
use Throwable;

/**
 * Shared plumbing for the authentication event listeners.
 */
abstract readonly class AuthenticationListener
{
    /**
     * The request is optional so the listeners degrade gracefully when an auth
     * event is fired outside an HTTP request (queue workers, console commands).
     */
    public function __construct(protected ?Request $request = null) {}

    protected function device(): DeviceContext
    {
        $request = $this->request ?? (app()->bound('request') ? app('request') : null);

        return DeviceContext::fromRequest($request instanceof Request ? $request : null);
    }

    /**
     * Run the listener body, failing open: errors are reported and logged and the
     * authentication flow carries on, unless strict mode is enabled.
     *
     * @param  Closure(DeviceContext): void  $callback
     */
    protected function safely(string $event, ?Model $user, Closure $callback): void
    {
        $device = null;

        try {
            $device = $this->device();
            $callback($device);
        } catch (Throwable $e) {
            report($e);

            AuthenticationLogger::logEvent('listener_failed', [
                'failed_event' => $event,
                ...$this->userContext($user),
                ...($device?->logContext() ?? []),
                'error' => $e->getMessage(),
            ], LogLevel::ERROR);

            if (config('auth-logger.strict')) {
                throw $e;
            }
        }
    }

    /**
     * @return array<string, mixed>
     */
    protected function userContext(?Model $user, ?string $guard = null): array
    {
        return array_filter([
            'guard' => $guard,
            'user_type' => $user?->getMorphClass(),
            'user_id' => $user?->getKey(),
        ], fn ($value) => $value !== null);
    }
}
