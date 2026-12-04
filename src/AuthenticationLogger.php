<?php

namespace Siberfx\AuthenticationLogger;

use Closure;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Notifications\Notification;
use Illuminate\Support\Facades\Log;
use Psr\Log\LogLevel;
use Siberfx\AuthenticationLogger\Models\AuthLogger;
use Siberfx\AuthenticationLogger\Traits\AuthenticationLoggable;
use Throwable;

/**
 * Small, stateless helpers shared by the listeners, the model and the trait.
 */
final class AuthenticationLogger
{
    /**
     * Log events that can be switched off one by one through the `logging.log_*` options.
     */
    private const array EVENT_TOGGLES = [
        'login' => 'log_successful_logins',
        'failed' => 'log_failed_logins',
        'logout' => 'log_logouts',
        'other-device-logout' => 'log_other_device_logouts',
    ];

    /**
     * @return class-string<AuthLogger>
     */
    public static function model(): string
    {
        return config('auth-logger.model') ?? AuthLogger::class;
    }

    /**
     * Whether the given user opted in to authentication logging.
     */
    public static function tracks(mixed $user): bool
    {
        return $user instanceof Model
            && in_array(AuthenticationLoggable::class, class_uses_recursive($user), true);
    }

    /**
     * The client IP address, honouring forwarded headers only from trusted proxies.
     *
     * Symfony only reads `X-Forwarded-For` when the direct peer is a trusted proxy
     * (configure them with `$middleware->trustProxies()`), so a spoofed header from
     * an untrusted client is ignored and its `REMOTE_ADDR` is used. Anything that is
     * not a valid IP address is discarded.
     */
    public static function resolveTrustedIp(?Request $request): ?string
    {
        if ($request === null) {
            return null;
        }

        foreach ([$request->ip(), $request->server('REMOTE_ADDR')] as $candidate) {
            if (is_string($candidate) && filter_var($candidate, FILTER_VALIDATE_IP) !== false) {
                return $candidate;
            }
        }

        return null;
    }

    /**
     * Apply the `privacy.ip_anonymize` setting to an IP address.
     */
    public static function anonymizeIp(?string $ip): ?string
    {
        if ($ip === null || ! config('auth-logger.privacy.ip_anonymize')) {
            return $ip;
        }

        return self::maskIp($ip);
    }

    /**
     * Zero the host part of an IP address, keeping the configured prefix length.
     */
    public static function maskIp(string $ip, ?int $ipv4Prefix = null, ?int $ipv6Prefix = null): string
    {
        $packed = @inet_pton($ip);

        if ($packed === false) {
            return $ip;
        }

        $prefix = strlen($packed) === 4
            ? $ipv4Prefix ?? (int) config('auth-logger.privacy.ipv4_prefix', 16)
            : $ipv6Prefix ?? (int) config('auth-logger.privacy.ipv6_prefix', 64);

        $bits = strlen($packed) * 8;
        $prefix = max(0, min($bits, $prefix));
        $masked = '';

        foreach (str_split($packed) as $index => $byte) {
            $keep = max(0, min(8, $prefix - $index * 8));
            $masked .= chr(ord($byte) & (0xFF << (8 - $keep)) & 0xFF);
        }

        return (string) inet_ntop($masked);
    }

    /**
     * Strip markup and control characters from a user agent and cap its length.
     */
    public static function sanitizeUserAgent(?string $userAgent): ?string
    {
        if ($userAgent === null) {
            return null;
        }

        $clean = strip_tags(mb_scrub($userAgent, 'UTF-8'));
        $clean = (string) preg_replace('/[\x00-\x1F\x7F]+/u', ' ', $clean);
        $clean = trim((string) preg_replace('/\s+/u', ' ', $clean));
        $clean = mb_substr($clean, 0, max(1, (int) config('auth-logger.device.user_agent_max_length', 500)));

        return $clean === '' ? null : $clean;
    }

    /**
     * Neutralise Markdown in client-controlled values (user agent, account name)
     * before they are placed in a Markdown mail, so a crafted user agent cannot
     * inject links or formatting. HTML is escaped separately by Blade's {{ }}.
     */
    public static function escapeMarkdown(mixed $value): string
    {
        if (! is_scalar($value)) {
            return '';
        }

        return (string) preg_replace('/([\\\\`*_{}\[\]()#+!|~])/', '\\\\$1', (string) $value);
    }

    /**
     * The correlation id sent with the request, if any.
     */
    public static function correlationId(?Request $request): ?string
    {
        $header = config('auth-logger.logging.correlation_header');

        if ($request === null || ! is_string($header) || $header === '') {
            return null;
        }

        $value = $request->header($header);

        if (! is_string($value) || $value === '') {
            return null;
        }

        return mb_substr((string) preg_replace('/[^\w.:\-]/', '', $value), 0, 128) ?: null;
    }

    /**
     * Write a structured authentication event to the configured log channel.
     *
     * Never throws: a broken log channel must not break authentication.
     *
     * @param  array<string, mixed>  $context
     */
    public static function logEvent(string $event, array $context = [], ?string $level = null): void
    {
        $config = (array) config('auth-logger.logging', []);

        if (! ($config['enabled'] ?? true)) {
            return;
        }

        $toggle = self::EVENT_TOGGLES[$event] ?? null;

        if ($toggle !== null && ! ($config[$toggle] ?? true)) {
            return;
        }

        try {
            Log::channel($config['channel'] ?? null)->log(
                $level ?? self::level($config['level'] ?? null),
                "auth-logger.{$event}",
                ['event' => $event, ...$context],
            );
        } catch (Throwable $e) {
            report($e);
        }
    }

    /**
     * Run the callback in a transaction on the log model's connection.
     *
     * @template TReturn
     *
     * @param  Closure(): TReturn  $callback
     * @return TReturn
     */
    public static function transaction(Closure $callback): mixed
    {
        $model = self::model();

        return (new $model)->getConnection()->transaction($callback);
    }

    /**
     * Send one of the package notifications. A failing notification (mail server
     * down, queue unavailable) is reported and logged; the audit log is kept.
     *
     * @param  'new-device'|'failed-login'  $type
     * @param  class-string<Notification>  $default
     * @param  array<string, mixed>  $context
     */
    public static function notify(Model $user, string $type, AuthLogger $log, string $default, array $context = []): bool
    {
        $class = config("auth-logger.notifications.{$type}.template") ?? $default;

        try {
            $user->notify(new $class($log));

            return true;
        } catch (Throwable $e) {
            report($e);

            self::logEvent('notification_failed', [
                ...$context,
                'notification' => $class,
                'error' => $e->getMessage(),
            ], LogLevel::ERROR);

            return false;
        }
    }

    /**
     * Resolve the location of an IP address through torann/geoip, when it is installed and enabled.
     *
     * @param  'new-device'|'failed-login'  $notification
     * @return array<string, mixed>|null
     */
    public static function location(?string $ipAddress, string $notification): ?array
    {
        if ($ipAddress === null
            || ! config("auth-logger.notifications.{$notification}.location")
            || ! function_exists('geoip')) {
            return null;
        }

        try {
            return geoip()->getLocation($ipAddress)?->toArray();
        } catch (Throwable $e) {
            report($e);

            return null;
        }
    }

    /**
     * Normalise a configured PSR-3 log level, falling back to "info".
     */
    public static function level(mixed $level): string
    {
        $levels = [
            LogLevel::DEBUG, LogLevel::INFO, LogLevel::NOTICE, LogLevel::WARNING,
            LogLevel::ERROR, LogLevel::CRITICAL, LogLevel::ALERT, LogLevel::EMERGENCY,
        ];

        $level = is_string($level) ? strtolower($level) : null;

        return in_array($level, $levels, true) ? $level : LogLevel::INFO;
    }
}
