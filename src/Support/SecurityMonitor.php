<?php

namespace Siberfx\AuthenticationLogger\Support;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\RateLimiter;

/**
 * Cache-backed counters and heuristics: brute-force detection, notification
 * rate limiting, similar-device matching and impossible-travel detection.
 */
final class SecurityMonitor
{
    private const float EARTH_RADIUS_KM = 6371.0;

    /**
     * Count a failed login for the IP address and the account (when known).
     *
     * @return array{suspicious: bool, first_detection: bool, ip_attempts: int, user_attempts: int}
     */
    public static function recordFailedAttempt(?Model $user, DeviceContext $device): array
    {
        $config = (array) config('auth-logger.security.brute_force', []);
        $result = ['suspicious' => false, 'first_detection' => false, 'ip_attempts' => 0, 'user_attempts' => 0];

        if (! ($config['enabled'] ?? true)) {
            return $result;
        }

        $decay = max(1, (int) ($config['decay_minutes'] ?? 15)) * 60;

        if ($device->rawIp !== null) {
            $max = (int) ($config['max_attempts_per_ip'] ?? 10);
            $result['ip_attempts'] = RateLimiter::hit(self::key('bf-ip', $device->rawIp), $decay);
            self::evaluate($result, $result['ip_attempts'], $max);
        }

        if ($user !== null) {
            $max = (int) ($config['max_attempts_per_user'] ?? 10);
            $result['user_attempts'] = RateLimiter::hit(self::key('bf-user', self::userKey($user)), $decay);
            self::evaluate($result, $result['user_attempts'], $max);
        }

        return $result;
    }

    /**
     * Whether another failed-login notification may be sent to this account now.
     * Consumes one slot when it may.
     */
    public static function allowFailedLoginNotification(Model $user): bool
    {
        $config = (array) config('auth-logger.notifications.failed-login.rate_limit', []);

        if (! ($config['enabled'] ?? true)) {
            return true;
        }

        $key = self::key('notify-failed', self::userKey($user));
        $max = max(1, (int) ($config['max_attempts'] ?? 3));

        if (RateLimiter::tooManyAttempts($key, $max)) {
            return false;
        }

        RateLimiter::hit($key, max(1, (int) ($config['decay_minutes'] ?? 60)) * 60);

        return true;
    }

    /**
     * A device that shares its IP address or its user agent with an earlier successful login.
     */
    public static function isSimilarDevice(Model $user, DeviceContext $device): bool
    {
        if (! config('auth-logger.device.similar_matching') || ($device->ip === null && $device->userAgent === null)) {
            return false;
        }

        return $user->authentications()
            ->successful()
            ->where(function ($query) use ($device): void {
                $query->when($device->ip !== null, fn ($q) => $q->orWhere('ip_address', $device->ip))
                    ->when($device->userAgent !== null, fn ($q) => $q->orWhere('user_agent', $device->userAgent));
            })
            ->exists();
    }

    /**
     * Whether reaching `$location` at `$at` from the user's previous located login
     * would need a speed above the configured maximum.
     *
     * @param  array<string, mixed>|null  $location
     * @return array{distance_km: float, speed_kmh: float, previous_login_id: int|string}|null
     */
    public static function detectImpossibleTravel(Model $user, ?array $location, Carbon $at): ?array
    {
        $config = (array) config('auth-logger.security.impossible_travel', []);
        $current = self::coordinates($location);

        if (! ($config['enabled'] ?? false) || $current === null) {
            return null;
        }

        $previous = $user->authentications()
            ->successful()
            ->whereNotNull('location')
            ->limit(10)
            ->get()
            ->first(fn ($log) => self::coordinates($log->location) !== null && $log->login_at !== null);

        if ($previous === null) {
            return null;
        }

        $distance = self::distanceKm(self::coordinates($previous->location), $current);
        $hours = max(abs($at->getTimestamp() - $previous->login_at->getTimestamp()) / 3600, 1 / 60);
        $speed = $distance / $hours;

        if ($distance < (float) ($config['min_distance_km'] ?? 100) || $speed <= (float) ($config['max_speed_kmh'] ?? 900)) {
            return null;
        }

        return [
            'distance_km' => round($distance, 1),
            'speed_kmh' => round($speed, 1),
            'previous_login_id' => $previous->getKey(),
        ];
    }

    /**
     * Great-circle distance between two [lat, lon] pairs.
     *
     * @param  array{0: float, 1: float}  $from
     * @param  array{0: float, 1: float}  $to
     */
    public static function distanceKm(array $from, array $to): float
    {
        [$lat1, $lon1] = array_map(deg2rad(...), $from);
        [$lat2, $lon2] = array_map(deg2rad(...), $to);

        $a = sin(($lat2 - $lat1) / 2) ** 2 + cos($lat1) * cos($lat2) * sin(($lon2 - $lon1) / 2) ** 2;

        return 2 * self::EARTH_RADIUS_KM * asin(min(1.0, sqrt($a)));
    }

    /**
     * @param  array<string, mixed>|null  $location
     * @return array{0: float, 1: float}|null
     */
    private static function coordinates(?array $location): ?array
    {
        if ($location === null || ($location['default'] ?? false) === true) {
            return null;
        }

        $lat = $location['lat'] ?? $location['latitude'] ?? null;
        $lon = $location['lon'] ?? $location['longitude'] ?? null;

        return is_numeric($lat) && is_numeric($lon) ? [(float) $lat, (float) $lon] : null;
    }

    /**
     * @param  array{suspicious: bool, first_detection: bool, ip_attempts: int, user_attempts: int}  $result
     */
    private static function evaluate(array &$result, int $attempts, int $max): void
    {
        if ($max < 1 || $attempts <= $max) {
            return;
        }

        $result['suspicious'] = true;
        $result['first_detection'] = $result['first_detection'] || $attempts === $max + 1;
    }

    private static function userKey(Model $user): string
    {
        return $user->getMorphClass().':'.$user->getKey();
    }

    private static function key(string $prefix, string $value): string
    {
        return "auth-logger:{$prefix}:".hash('sha256', $value);
    }
}
