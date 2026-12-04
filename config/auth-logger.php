<?php

use Siberfx\AuthenticationLogger\Models\AuthLogger;
use Siberfx\AuthenticationLogger\Notifications\FailedLogin;
use Siberfx\AuthenticationLogger\Notifications\NewDevice;

return [

    /*
    |--------------------------------------------------------------------------
    | Database
    |--------------------------------------------------------------------------
    |
    | The table that stores authentication logs, and the Eloquent model used
    | to read and write it. Swap the model for your own subclass of
    | AuthLogger if you need extra behaviour.
    |
    */

    'table_name' => env('AUTH_LOGGER_TABLE', 'auth_logger'),

    'model' => AuthLogger::class,

    /*
    |--------------------------------------------------------------------------
    | Event Listeners
    |--------------------------------------------------------------------------
    |
    | Toggle which of Laravel's authentication events are recorded.
    |
    */

    'listeners' => [
        'login' => true,
        'failed' => true,
        'logout' => true,
        'other-device-logout' => true,
    ],

    /*
    |--------------------------------------------------------------------------
    | Strict Mode
    |--------------------------------------------------------------------------
    |
    | By default the listeners "fail open": when writing the log fails (for
    | example the database is unreachable) the error is reported and logged,
    | and the user's login carries on. Enable strict mode to rethrow those
    | errors instead, so authentication fails when it cannot be audited.
    |
    */

    'strict' => env('AUTH_LOGGER_STRICT', false),

    /*
    |--------------------------------------------------------------------------
    | Notifications
    |--------------------------------------------------------------------------
    |
    | "location" requires the torann/geoip package. When it is not installed,
    | the location is silently skipped.
    |
    | "rate_limit" caps how many failed-login notifications one account can
    | receive in a time window, so an attacker hammering a known e-mail
    | address cannot flood its owner's inbox. Suppressed notifications are
    | logged. The failed attempts themselves are always recorded.
    |
    */

    'notifications' => [
        'new-device' => [
            'enabled' => env('NEW_DEVICE_NOTIFICATION', false),
            'location' => env('NEW_DEVICE_NOTIFICATION_LOCATION', false),
            'template' => NewDevice::class,
        ],

        'failed-login' => [
            'enabled' => env('FAILED_LOGIN_NOTIFICATION', true),
            'location' => env('FAILED_LOGIN_NOTIFICATION_LOCATION', false),
            'template' => FailedLogin::class,
            'rate_limit' => [
                'enabled' => env('FAILED_LOGIN_NOTIFICATION_RATE_LIMIT', true),
                'max_attempts' => env('FAILED_LOGIN_NOTIFICATION_MAX', 3),
                'decay_minutes' => env('FAILED_LOGIN_NOTIFICATION_DECAY', 60),
            ],
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | Logging
    |--------------------------------------------------------------------------
    |
    | Besides the database, every authentication event is written as a
    | structured log entry, ready for a SIEM. Point "channel" at a dedicated
    | channel from config/logging.php (e.g. "security", "syslog", "slack");
    | null uses the application's default channel.
    |
    | Routine events use "level". Security events always use a fixed level:
    | suppressed notifications and similar devices are "warning", brute-force
    | and impossible-travel detections are "critical", listener failures are
    | "error".
    |
    | A correlation id is read from "correlation_header" and added to every
    | entry so the event can be joined with other logs of the same request.
    |
    */

    'logging' => [
        'enabled' => env('AUTH_LOGGER_LOG_ENABLED', true),
        'channel' => env('AUTH_LOGGER_LOG_CHANNEL'),
        'level' => env('AUTH_LOGGER_LOG_LEVEL', 'info'),
        'correlation_header' => env('AUTH_LOGGER_CORRELATION_HEADER', 'X-Correlation-ID'),
        'log_successful_logins' => true,
        'log_failed_logins' => true,
        'log_logouts' => true,
        'log_other_device_logouts' => true,
    ],

    /*
    |--------------------------------------------------------------------------
    | Security
    |--------------------------------------------------------------------------
    |
    | Brute-force detection counts failed logins per IP address (also for
    | unknown accounts) and per account within "decay_minutes". Attempts over
    | the threshold are flagged as suspicious, the first one is logged at
    | "critical" level, and the failed-login notification is skipped when
    | "skip_notification" is enabled.
    |
    | Impossible-travel detection compares the location of a successful login
    | with the previous one and flags it when the user would have had to
    | travel faster than "max_speed_kmh". It needs torann/geoip and the
    | new-device "location" option.
    |
    */

    'security' => [
        'brute_force' => [
            'enabled' => env('AUTH_LOGGER_BRUTE_FORCE_DETECTION', true),
            'max_attempts_per_ip' => 10,
            'max_attempts_per_user' => 10,
            'decay_minutes' => 15,
            'skip_notification' => true,
        ],

        'impossible_travel' => [
            'enabled' => env('AUTH_LOGGER_IMPOSSIBLE_TRAVEL', false),
            'max_speed_kmh' => 900,
            'min_distance_km' => 100,
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | Devices
    |--------------------------------------------------------------------------
    |
    | A device is identified by a keyed hash of "fingerprint_fields". Allowed
    | values: "ip", "user_agent", "accept_language", "header:<Name>" and
    | "input:<field>" (e.g. a screen resolution posted by your login form).
    |
    | With "similar_matching" enabled, a login whose IP *or* user agent was
    | already seen on a successful login is treated as a similar device: it is
    | logged as a warning but does not send the new-device notification.
    | This cuts false alarms from mobile networks, VPNs and browser updates.
    |
    | "user_agent_max_length" caps how much of the user agent is stored.
    |
    */

    'device' => [
        'fingerprint_fields' => ['ip', 'user_agent'],
        'similar_matching' => env('AUTH_LOGGER_SIMILAR_DEVICE_MATCHING', false),
        'user_agent_max_length' => 500,
    ],

    /*
    |--------------------------------------------------------------------------
    | Logout
    |--------------------------------------------------------------------------
    |
    | When a logout cannot be matched to an open session of the same device,
    | nothing is written by default. Enable "create_if_missing" to record a
    | logout-only entry instead (it is stored as an unsuccessful login).
    |
    */

    'logout' => [
        'create_if_missing' => false,
    ],

    /*
    |--------------------------------------------------------------------------
    | Privacy (GDPR)
    |--------------------------------------------------------------------------
    |
    | IP addresses are personal data. With "ip_anonymize" enabled only the
    | network part is stored: "ipv4_prefix" / "ipv6_prefix" bits are kept and
    | the rest is zeroed (16 / 64 keeps 203.0.0.0 and 2001:db8:1:2::).
    |
    | "anonymize_after_days" is a retention period for the personal data
    | itself, separate from "purge": `php artisan auth-logger:anonymize`
    | masks the IP address, drops the location and the device fingerprint of
    | older logs while keeping the audit trail. null disables it.
    |
    */

    'privacy' => [
        'ip_anonymize' => env('AUTH_LOGGER_IP_ANONYMIZE', false),
        'ipv4_prefix' => 16,
        'ipv6_prefix' => 64,
        'anonymize_after_days' => env('AUTH_LOGGER_ANONYMIZE_AFTER_DAYS'),
    ],

    /*
    |--------------------------------------------------------------------------
    | Encryption
    |--------------------------------------------------------------------------
    |
    | Encrypt the IP address at rest with the application key. Encrypted IPs
    | cannot be searched with SQL: use AuthLogger::findByIp() instead, which
    | decrypts while reading. Existing plaintext rows stay readable.
    |
    */

    'encryption' => [
        'encrypt_ip' => env('AUTH_LOGGER_ENCRYPT_IP', false),
    ],

    /*
    |--------------------------------------------------------------------------
    | Pruning
    |--------------------------------------------------------------------------
    |
    | Logs older than this many days are permanently removed by
    | `php artisan model:prune`, including soft-deleted ones.
    | Set to null to keep logs forever.
    |
    */

    'purge' => env('AUTH_LOGGER_PURGE_DAYS', 60),

];
