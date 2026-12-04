<?php

namespace Siberfx\AuthenticationLogger\Models;

use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\MassPrunable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\MorphTo;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Carbon;
use Siberfx\AuthenticationLogger\AuthenticationLogger;
use Siberfx\AuthenticationLogger\Casts\EncryptedIp;
use Siberfx\AuthenticationLogger\Database\Factories\AuthenticationLogFactory;
use Siberfx\AuthenticationLogger\Support\DeviceContext;

/**
 * @property int $id
 * @property string $authenticatable_type
 * @property int|string $authenticatable_id
 * @property string|null $ip_address
 * @property string|null $user_agent
 * @property string|null $device_fingerprint
 * @property Carbon|null $login_at
 * @property bool $login_successful
 * @property bool $remembered
 * @property bool $suspicious
 * @property Carbon|null $logout_at
 * @property bool $cleared_by_user
 * @property array<string, mixed>|null $location
 * @property Carbon|null $anonymized_at
 * @property Carbon|null $deleted_at
 * @property-read string|null $city
 * @property-read string|null $region
 * @property-read string|null $country
 * @property-read string|null $country_code
 */
#[UseFactory(AuthenticationLogFactory::class)]
class AuthLogger extends Model
{
    /** @use HasFactory<AuthenticationLogFactory> */
    use HasFactory;

    use MassPrunable;
    use SoftDeletes;

    public $timestamps = false;

    protected $fillable = [
        'ip_address',
        'user_agent',
        'device_fingerprint',
        'login_at',
        'login_successful',
        'remembered',
        'suspicious',
        'logout_at',
        'cleared_by_user',
        'location',
        'anonymized_at',
    ];

    protected $hidden = [
        'device_fingerprint',
    ];

    protected function casts(): array
    {
        return [
            'ip_address' => EncryptedIp::class,
            'cleared_by_user' => 'boolean',
            'location' => 'array',
            'login_successful' => 'boolean',
            'remembered' => 'boolean',
            'suspicious' => 'boolean',
            'login_at' => 'datetime',
            'logout_at' => 'datetime',
            'anonymized_at' => 'datetime',
        ];
    }

    public function getTable(): string
    {
        return config('auth-logger.table_name') ?? parent::getTable();
    }

    public function authenticatable(): MorphTo
    {
        return $this->morphTo();
    }

    /**
     * Logs older than the configured `purge` days are permanently removed by
     * `model:prune`, soft-deleted ones included.
     */
    public function prunable(): Builder
    {
        $days = config('auth-logger.purge');

        if ($days === null || $days === '') {
            return static::query()->whereRaw('1 = 0');
        }

        $cutoff = now()->subDays((int) $days);

        return static::withTrashed()->where(function (Builder $query) use ($cutoff): void {
            $query->where('login_at', '<', $cutoff)
                ->orWhere(fn (Builder $q) => $q->whereNull('login_at')->where('logout_at', '<', $cutoff));
        });
    }

    public function isSuspicious(): bool
    {
        return $this->suspicious;
    }

    /**
     * Mask the IP address and drop the location and fingerprint of logs older
     * than `$days` (default: `privacy.anonymize_after_days`). Works on encrypted
     * IP addresses as well. Returns the number of anonymized logs.
     */
    public static function anonymizeOldLogs(?int $days = null): int
    {
        $days ??= is_numeric($configured = config('auth-logger.privacy.anonymize_after_days')) ? (int) $configured : null;

        if ($days === null) {
            return 0;
        }

        $count = 0;

        static::withTrashed()
            ->whereNull('anonymized_at')
            ->where(fn (Builder $q) => $q->where('login_at', '<', now()->subDays($days))
                ->orWhere(fn (Builder $q) => $q->whereNull('login_at')->where('logout_at', '<', now()->subDays($days))))
            ->chunkById(500, function (Collection $logs) use (&$count): void {
                foreach ($logs as $log) {
                    /** @var static $log */
                    $log->ip_address = $log->ip_address === null ? null : AuthenticationLogger::maskIp($log->ip_address);
                    $location = array_filter(['country' => $log->country, 'iso_code' => $log->country_code]);
                    $log->location = $location === [] ? null : $location;
                    $log->device_fingerprint = null;
                    $log->anonymized_at = now();
                    $log->saveQuietly();
                    $count++;
                }
            });

        return $count;
    }

    /**
     * Find logs by IP address. Uses SQL when IPs are stored in plaintext and
     * decrypts while streaming when `encryption.encrypt_ip` is enabled.
     *
     * @param  Builder<static>|null  $query
     * @return Collection<int, static>
     */
    public static function findByIp(string $ip, ?Builder $query = null): Collection
    {
        $query ??= static::query();

        if (! config('auth-logger.encryption.encrypt_ip')) {
            return $query->where('ip_address', $ip)->get();
        }

        return new Collection(
            $query->lazyById(500)->filter(fn (self $log) => $log->ip_address === $ip)->values()->all()
        );
    }

    /**
     * User agents are sanitized on write: markup and control characters are
     * stripped and the length is capped.
     */
    protected function userAgent(): Attribute
    {
        return Attribute::make(set: fn (?string $value) => AuthenticationLogger::sanitizeUserAgent($value));
    }

    protected function city(): Attribute
    {
        return Attribute::get(fn () => $this->locationValue('city'));
    }

    protected function region(): Attribute
    {
        return Attribute::get(fn () => $this->locationValue('state_name', 'region', 'state'));
    }

    protected function country(): Attribute
    {
        return Attribute::get(fn () => $this->locationValue('country'));
    }

    protected function countryCode(): Attribute
    {
        return Attribute::get(fn () => $this->locationValue('iso_code', 'country_code'));
    }

    #[Scope]
    protected function successful(Builder $query): void
    {
        $query->where('login_successful', true);
    }

    #[Scope]
    protected function failed(Builder $query): void
    {
        $query->where('login_successful', false);
    }

    #[Scope]
    protected function suspicious(Builder $query): void
    {
        $query->where('suspicious', true);
    }

    /**
     * Successful logins that have not been logged out.
     */
    #[Scope]
    protected function active(Builder $query): void
    {
        $query->where('login_successful', true)->whereNull('logout_at');
    }

    /**
     * Match on the raw IP address and user agent.
     */
    #[Scope]
    protected function fromDevice(Builder $query, ?string $ipAddress, ?string $userAgent): void
    {
        $query->where('ip_address', $ipAddress)->where('user_agent', $userAgent);
    }

    /**
     * Match on the device fingerprint, falling back to IP address + user agent for
     * logs written before fingerprints existed.
     */
    #[Scope]
    protected function forDevice(Builder $query, DeviceContext $device): void
    {
        $query->where(function (Builder $query) use ($device): void {
            $query->where('device_fingerprint', $device->fingerprint)
                ->orWhere(fn (Builder $q) => $q->whereNull('device_fingerprint')
                    ->where('ip_address', $device->ip)
                    ->where('user_agent', $device->userAgent));
        });
    }

    private function locationValue(string ...$keys): ?string
    {
        $location = $this->location;

        if (! is_array($location) || ($location['default'] ?? false) === true) {
            return null;
        }

        foreach ($keys as $key) {
            if (isset($location[$key]) && is_scalar($location[$key]) && $location[$key] !== '') {
                return (string) $location[$key];
            }
        }

        return null;
    }
}
