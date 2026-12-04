# Authentication Logger for Laravel

[![Latest Version on Packagist](https://img.shields.io/packagist/v/siberfx/authentication-logger.svg?style=flat-square)](https://packagist.org/packages/siberfx/authentication-logger)
[![Total Downloads](https://img.shields.io/packagist/dt/siberfx/authentication-logger.svg?style=flat-square)](https://packagist.org/packages/siberfx/authentication-logger)
[![Tests](https://img.shields.io/github/actions/workflow/status/siberfx/authentication-logger/run-tests.yml?branch=main&label=tests&style=flat-square)](https://github.com/siberfx/authentication-logger/actions/workflows/run-tests.yml)
[![PHP](https://img.shields.io/badge/PHP-8.4%20%7C%208.5-777BB4?style=flat-square&logo=php&logoColor=white)](https://www.php.net/releases/)
[![Laravel](https://img.shields.io/badge/Laravel-12.x%20%7C%2013.x-FF2D20?style=flat-square&logo=laravel&logoColor=white)](https://laravel.com)
[![License](https://img.shields.io/packagist/l/siberfx/authentication-logger.svg?style=flat-square)](LICENSE.md)

Track every authentication on your Laravel application — **successful logins, failed attempts, logouts and "log out other devices"** — together with the IP address, user agent and (optionally) the geographic location. Users are notified when their account is accessed from a **new device** or when a **login attempt fails**, and every event is written to a structured log ready for your SIEM.

---

## Features

- 📝 Logs **logins, failed logins, logouts** and **other-device logouts** automatically.
- 🔔 **New device** and **failed login** notifications (queued, any notification channel), **rate limited** against notification bombing.
- 🛡️ **Brute-force** and **impossible-travel** detection; suspicious attempts are flagged and logged at `critical` level.
- 📜 **Structured logging** to a dedicated channel with correlation ids.
- 🔐 Optional **IP encryption at rest**, **IP anonymization** and a **GDPR retention** command.
- 🖐️ Configurable **device fingerprint** and "similar device" matching to cut false alarms.
- 🗑️ **Soft deletes** protect the audit trail; built-in **pruning** through `model:prune`.
- 🩺 `php artisan auth-logger:check` health check for CI/CD.
- 🧩 Fully configurable: table, model, notification classes, each listener can be toggled.
- ✅ Works with **any authenticatable model** and any guard; models without the trait are ignored.
- 🚀 PHP 8.4+, Laravel 12+ attributes, PHPStan + Pint, full Pest test suite.

## Requirements

| Package version | PHP      | Laravel    |
| --------------- | -------- | ---------- |
| **9.x**         | 8.4, 8.5 | 12.x, 13.x |
| 8.x             | 8.4, 8.5 | 12.x, 13.x |

## Installation

Install the package via Composer:

```bash
composer require siberfx/authentication-logger
```

The service provider is registered automatically through package auto-discovery.

Publish and run the migrations:

```bash
php artisan vendor:publish --tag="auth-logger-migrations"
php artisan migrate
```

Optionally publish the config file, views and translations:

```bash
php artisan vendor:publish --tag="auth-logger-config"
php artisan vendor:publish --tag="auth-logger-views"
php artisan vendor:publish --tag="auth-logger-translations"
```

| Tag                        | Publishes to                          |
| -------------------------- | ------------------------------------- |
| `auth-logger-config`       | `config/auth-logger.php`              |
| `auth-logger-migrations`   | `database/migrations/`                |
| `auth-logger-views`        | `resources/views/vendor/auth-logger/` |
| `auth-logger-translations` | `lang/vendor/auth-logger/`            |

Finally verify the installation:

```bash
php artisan auth-logger:check
```

## Setup

Add the `AuthenticationLoggable` and `Notifiable` traits to every authenticatable model you want to track:

```php
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Siberfx\AuthenticationLogger\Traits\AuthenticationLoggable;

class User extends Authenticatable
{
    use AuthenticationLoggable;
    use Notifiable;
}
```

No event registration is required.

### Behind a load balancer or proxy (important)

The IP address is taken from `$request->ip()`, which only trusts `X-Forwarded-For` when the request comes from a **trusted proxy**. Without that configuration a spoofed header is ignored and the proxy's address is logged. When your app runs behind a load balancer, CDN or reverse proxy, trust it in `bootstrap/app.php`:

```php
->withMiddleware(function (Middleware $middleware) {
    $middleware->trustProxies(at: ['10.0.0.0/8']); // your proxy addresses, never '*' on a public host
})
```

## How It Works

The package listens for Laravel's built-in authentication events:

| Event                                      | Listener                    | What is recorded                                                                       |
| ------------------------------------------ | --------------------------- | -------------------------------------------------------------------------------------- |
| `Illuminate\Auth\Events\Login`             | `LoginListener`             | A successful login (and whether "remember me" was used). Sends the **new device** notification for unknown devices. |
| `Illuminate\Auth\Events\Failed`            | `FailedLoginListener`       | A failed attempt against an existing account. Sends the **failed login** notification. Attempts against unknown accounts are logged and counted for brute-force detection, but get no database row. |
| `Illuminate\Auth\Events\Logout`            | `LogoutListener`            | Sets `logout_at` on the open session of the current device.                            |
| `Illuminate\Auth\Events\OtherDeviceLogout` | `OtherDeviceLogoutListener` | Marks all other open sessions as `cleared_by_user` and sets their `logout_at`.         |

A **device** is identified by a keyed hash of its IP address and user agent (configurable, see [Devices](#devices)). `Auth::logoutOtherDevices($password)` fires the `OtherDeviceLogout` event.

Listeners **fail open**: when the log cannot be written (e.g. the database is down) the error is reported and logged, and the login carries on. Set `AUTH_LOGGER_STRICT=true` to rethrow instead, so authentication fails when it cannot be audited.

Each listener can be disabled in the `listeners` config section.

## Configuration

The published `config/auth-logger.php` is fully documented. The sections are:

| Section         | Purpose                                                                              |
| --------------- | ------------------------------------------------------------------------------------ |
| `table_name`, `model` | Storage table and Eloquent model (swap for a subclass of `AuthLogger`).        |
| `listeners`     | Toggle each auth event.                                                              |
| `strict`        | Rethrow listener errors instead of failing open.                                     |
| `notifications` | Enable, locate, template and rate-limit the `new-device` / `failed-login` notifications. |
| `logging`       | Structured log channel, level, correlation header and per-event toggles.             |
| `security`      | Brute-force and impossible-travel detection.                                         |
| `device`        | Fingerprint fields, similar-device matching, user agent length.                      |
| `logout`        | Whether an unmatched logout creates a record.                                        |
| `privacy`       | IP anonymization and personal-data retention.                                        |
| `encryption`    | Encrypt IP addresses at rest.                                                        |
| `purge`         | Days after which logs are pruned.                                                    |

### Environment variables

| Variable                               | Default            | Description                                              |
| -------------------------------------- | ------------------ | -------------------------------------------------------- |
| `AUTH_LOGGER_TABLE`                    | `auth_logger`      | Table name for the logs.                                 |
| `AUTH_LOGGER_STRICT`                   | `false`            | Rethrow listener errors.                                 |
| `NEW_DEVICE_NOTIFICATION`              | `false`            | Send the new device notification.                        |
| `NEW_DEVICE_NOTIFICATION_LOCATION`     | `false`            | Resolve the location for logins.                         |
| `FAILED_LOGIN_NOTIFICATION`            | `true`             | Send the failed login notification.                      |
| `FAILED_LOGIN_NOTIFICATION_LOCATION`   | `false`            | Resolve the location for failed logins.                  |
| `FAILED_LOGIN_NOTIFICATION_RATE_LIMIT` | `true`             | Rate limit failed login notifications per account.       |
| `FAILED_LOGIN_NOTIFICATION_MAX`        | `3`                | Notifications allowed per window.                        |
| `FAILED_LOGIN_NOTIFICATION_DECAY`      | `60`               | Window length in minutes.                                |
| `AUTH_LOGGER_LOG_ENABLED`              | `true`             | Write structured log entries.                            |
| `AUTH_LOGGER_LOG_CHANNEL`              | `null` (default)   | Log channel from `config/logging.php`.                   |
| `AUTH_LOGGER_LOG_LEVEL`                | `info`             | Level of routine events.                                 |
| `AUTH_LOGGER_CORRELATION_HEADER`       | `X-Correlation-ID` | Request header holding the correlation id.               |
| `AUTH_LOGGER_BRUTE_FORCE_DETECTION`    | `true`             | Flag brute-force attempts.                               |
| `AUTH_LOGGER_IMPOSSIBLE_TRAVEL`        | `false`            | Flag impossible travel (needs geoip).                    |
| `AUTH_LOGGER_SIMILAR_DEVICE_MATCHING`  | `false`            | Treat same-IP or same-browser logins as known.           |
| `AUTH_LOGGER_IP_ANONYMIZE`             | `false`            | Store only the network part of IP addresses.             |
| `AUTH_LOGGER_ANONYMIZE_AFTER_DAYS`     | `null`             | Personal-data retention for `auth-logger:anonymize`.     |
| `AUTH_LOGGER_ENCRYPT_IP`               | `false`            | Encrypt IP addresses at rest.                            |
| `AUTH_LOGGER_PURGE_DAYS`               | `60`               | Age in days after which logs are pruned.                 |

## Usage

### Login history helpers

The `AuthenticationLoggable` trait adds the following to your model:

```php
$user->authentications;          // Collection of all logs, newest first
$user->latestAuthentication;     // The most recent log (eager-loadable)

$user->lastLoginAt();            // ?Carbon  — including failed attempts
$user->lastSuccessfulLoginAt();  // ?Carbon
$user->lastLoginIp();            // ?string  — including failed attempts
$user->lastSuccessfulLoginIp();  // ?string

$user->previousLoginAt();        // ?Carbon  — the successful login before the current one
$user->previousLoginIp();        // ?string
```

A common use is showing a "last seen" hint after login:

```blade
@if ($at = auth()->user()->previousLoginAt())
    Your last login was {{ $at->diffForHumans() }} from {{ auth()->user()->previousLoginIp() }}.
@endif
```

### Query scopes

```php
use Siberfx\AuthenticationLogger\Models\AuthLogger;

AuthLogger::successful()->count();
AuthLogger::failed()->where('login_at', '>=', now()->subDay())->get();
AuthLogger::suspicious()->latest('login_at')->get();   // brute force / impossible travel
$user->authentications()->active()->get();              // open sessions
$user->authentications()->fromDevice($ip, $userAgent)->exists();
```

Eager load the latest log to avoid N+1 queries in admin listings:

```php
User::with('latestAuthentication')->paginate();
```

### Log attributes

```php
$log->login_successful;   // bool
$log->remembered;         // bool — "remember me" login
$log->suspicious;         // bool — also $log->isSuspicious()
$log->cleared_by_user;    // bool — ended through "log out other devices"

$log->city;               // ?string — location accessors, null for geoip default locations
$log->region;
$log->country;
$log->country_code;
```

### Displaying the log

The package ships a Blade component that escapes every value:

```blade
<x-auth-logger::log-table :logs="auth()->user()->authentications()->limit(20)->get()" />

{{-- admin view across users --}}
<x-auth-logger::log-table :logs="AuthLogger::with('authenticatable')->latest('login_at')->paginate()" show-user />
```

Publish it with `--tag="auth-logger-views"` and edit `resources/views/vendor/auth-logger/components/log-table.blade.php` to restyle it. Rows get the `auth-logger-failed` and `auth-logger-suspicious` classes.

> **Security:** user agents come from the client. They are sanitized when stored, but always render them with `{{ $log->user_agent }}` (never `{!! !!}`) in your own views.

> **Tip:** for friendlier browser names, parse `user_agent` with a library such as `jenssegers/agent` or `whichbrowser/parser`.

## Notifications

| Notification  | Sent when                                                                                                   | Default   |
| ------------- | ----------------------------------------------------------------------------------------------------------- | --------- |
| `NewDevice`   | A user logs in from a device that never logged in successfully before (skipped for users who registered in the last minute, and for similar devices when enabled). | Disabled |
| `FailedLogin` | A login attempt against an existing account fails.                                                          | Enabled   |

Both notifications implement `ShouldQueue`, so run a queue worker in production. A failing notification never breaks the login: it is reported, logged as `notification_failed`, and the log row is kept.

### Rate limiting

An attacker who knows a user's e-mail address could otherwise flood their inbox with failed-login mails. By default an account receives at most **3 failed-login notifications per 60 minutes**; further ones are suppressed and logged as `notification_suppressed`. Attempts flagged as brute force skip the notification entirely. The failed attempts themselves are always recorded.

```php
'failed-login' => [
    // ...
    'rate_limit' => ['enabled' => true, 'max_attempts' => 3, 'decay_minutes' => 60],
],
```

### Channels

Notifications are delivered via `mail` by default. Define `notifyAuthenticationLogVia()` on your model to choose other channels:

```php
public function notifyAuthenticationLogVia(): array
{
    return ['mail', 'database'];
}
```

Both notifications implement `toArray()`, so the `database` and `broadcast` channels work out of the box.

### Slack, Teams, Discord and webhooks

Install the channel (e.g. `composer require laravel/slack-notification-channel`), add the channel to `notifyAuthenticationLogVia()` and implement it in a custom notification:

```php
use Illuminate\Notifications\Slack\BlockKit\Blocks\SectionBlock;
use Illuminate\Notifications\Slack\SlackMessage;
use Siberfx\AuthenticationLogger\Notifications\FailedLogin;

class SlackFailedLogin extends FailedLogin
{
    public function toSlack(object $notifiable): SlackMessage
    {
        return (new SlackMessage)
            ->text('Failed login attempt')
            ->sectionBlock(function (SectionBlock $block) use ($notifiable) {
                $block->text("Failed login for *{$notifiable->email}*");
                $block->field("*IP*\n{$this->authLog->ip_address}")->markdown();
                $block->field("*Suspicious*\n".($this->authLog->suspicious ? 'yes' : 'no'))->markdown();
            });
    }
}
```

```php
// app/Models/User.php
public function notifyAuthenticationLogVia(): array
{
    return ['mail', 'slack'];
}

public function routeNotificationForSlack(): string
{
    return config('services.slack.notifications.channel');
}
```

```php
// config/auth-logger.php
'template' => \App\Notifications\SlackFailedLogin::class,
```

For Microsoft Teams, Discord or a generic webhook use the matching package from [laravel-notification-channels.com](https://laravel-notification-channels.com) and add a `toMicrosoftTeams()` / `toDiscord()` / `toWebhook()` method the same way. For team-wide alerts on brute force, prefer routing the [log channel](#logging) to Slack instead.

### Custom notifications

Extend a built-in notification (or the abstract `AuthenticationNotification`) and register it as the `template` in the config:

```php
use Illuminate\Notifications\Messages\MailMessage;
use Siberfx\AuthenticationLogger\Notifications\NewDevice;

class MyNewDevice extends NewDevice
{
    public function toMail(object $notifiable): MailMessage
    {
        return parent::toMail($notifiable)
            ->action('Review account activity', route('security.index'));
    }
}
```

The logged `AuthLogger` record is available as `$this->authLog`.

### Customising the emails

Publish the views with `--tag="auth-logger-views"` and edit:

- `resources/views/vendor/auth-logger/emails/new.blade.php`
- `resources/views/vendor/auth-logger/emails/failed.blade.php`
- `resources/views/vendor/auth-logger/emails/partials/details.blade.php`

The views receive `$account`, `$time`, `$ipAddress`, `$browser` and `$location`. Client-controlled values are passed through `AuthenticationLogger::escapeMarkdown()` so a crafted user agent cannot inject links into the mail — keep that when customising. All strings are translatable through the JSON translation file.

## Logging

Every event is written as a structured entry (`auth-logger.login`, `auth-logger.failed`, …) with context such as `user_type`, `user_id`, `guard`, `ip_address`, `user_agent`, `device_fingerprint`, `log_id` and `correlation_id`. Route it to a dedicated channel for your SIEM:

```php
// config/logging.php
'channels' => [
    'security' => [
        'driver' => 'daily',
        'path' => storage_path('logs/security.log'),
        'formatter' => Monolog\Formatter\JsonFormatter::class,
        'days' => 90,
    ],
],
```

```dotenv
AUTH_LOGGER_LOG_CHANNEL=security
```

| Event                    | Level      |
| ------------------------ | ---------- |
| `login`, `failed`, `logout`, `other-device-logout` | `logging.level` (default `info`) |
| `logout_without_session` | `notice`   |
| `similar_device`, `notification_suppressed` | `warning` |
| `listener_failed`, `notification_failed` | `error` |
| `brute_force_detected`, `impossible_travel` | `critical` |

Routine events can be switched off one by one (`log_successful_logins`, `log_failed_logins`, `log_logouts`, `log_other_device_logouts`) or all at once with `AUTH_LOGGER_LOG_ENABLED=false`. The correlation id is read from the `X-Correlation-ID` header (configurable).

## Security

### Brute-force detection

Failed logins are counted in the cache per IP address — **including attempts against accounts that do not exist** — and per account. Over the threshold (default 10 within 15 minutes) attempts are stored with `suspicious = true`, the first one is logged as `brute_force_detected` at `critical` level, and the failed-login notification is skipped.

```php
'security' => [
    'brute_force' => [
        'enabled' => true,
        'max_attempts_per_ip' => 10,
        'max_attempts_per_user' => 10,
        'decay_minutes' => 15,
        'skip_notification' => true,
    ],
],
```

This package detects and records; to actually **block** attackers, combine it with Laravel's login throttling (`RateLimiter` / `throttle` middleware).

### Impossible travel

With `AUTH_LOGGER_IMPOSSIBLE_TRAVEL=true` (requires [location tracking](#location-tracking) for new-device logins), a successful login whose location is more than `min_distance_km` (100) away from the previous located login, at a speed above `max_speed_kmh` (900), is flagged `suspicious` and logged as `impossible_travel` at `critical` level.

### Devices

```php
'device' => [
    'fingerprint_fields' => ['ip', 'user_agent'],
    'similar_matching' => false,
    'user_agent_max_length' => 500,
],
```

- `fingerprint_fields` — `ip`, `user_agent`, `accept_language`, `header:<Name>` and `input:<field>` (for example a screen resolution your login form posts as a hidden field: `input:screen`). The fingerprint is an HMAC with your `APP_KEY`, stored in `device_fingerprint`.
- `similar_matching` — a login that shares its IP **or** its user agent with an earlier successful login is logged as `similar_device` (warning) without sending the new-device notification. This avoids false alarms from mobile networks, VPNs and browser updates.

### Encryption at rest

```dotenv
AUTH_LOGGER_ENCRYPT_IP=true
```

IP addresses are encrypted with the application key. Device recognition keeps working through the fingerprint and rows written before encryption was enabled stay readable. Encrypted values cannot be searched with SQL; use `findByIp()`, which decrypts while streaming:

```php
AuthLogger::findByIp('203.0.113.7');
AuthLogger::findByIp('203.0.113.7', AuthLogger::failed()); // optionally narrowed
```

> Rotating `APP_KEY` makes encrypted IPs unreadable unless you keep the old key in `APP_PREVIOUS_KEYS`.

## Privacy (GDPR)

IP addresses are personal data. The package helps you minimise and expire them:

- **Anonymize on write** — `AUTH_LOGGER_IP_ANONYMIZE=true` keeps only the network part (`privacy.ipv4_prefix` / `ipv6_prefix`, default `/16` and `/64`: `203.0.113.77` → `203.0.0.0`). The location is still resolved from the full address before it is discarded.
- **Retention of personal data** — set `AUTH_LOGGER_ANONYMIZE_AFTER_DAYS` and schedule the command; older logs keep their audit value (time, result, account) but their IP is masked and the location (except the country) and fingerprint are removed:

  ```php
  Schedule::command('auth-logger:anonymize')->daily();
  // or ad hoc: php artisan auth-logger:anonymize --days=30
  // or in code: AuthLogger::anonymizeOldLogs(30);
  ```

- **Right to erasure** — delete a user's history permanently with `$user->authentications()->withTrashed()->forceDelete();`.
- **Storage limitation** — `purge` removes logs entirely after the configured days.

Document the chosen retention periods in your privacy policy; the defaults (60 days, no anonymization) are a starting point, not legal advice.

## Location Tracking

To record where a login came from, install [`torann/geoip`](https://github.com/Torann/laravel-geoip) and publish its config:

```bash
composer require torann/geoip
php artisan vendor:publish --provider="Torann\GeoIP\GeoIPServiceProvider" --tag=config
```

Then enable location per notification type:

```dotenv
NEW_DEVICE_NOTIFICATION_LOCATION=true
FAILED_LOGIN_NOTIFICATION_LOCATION=true
```

The location is stored in the `location` JSON column. When `torann/geoip` is not installed, or the lookup fails, the location is skipped silently (errors are reported, never thrown).

> **Note:** when working locally, `geoip` returns its configured *default* location. The mail templates and accessors ignore default locations.

## Pruning and Soft Deletes

`AuthLogger` uses `SoftDeletes`: `$log->delete()` keeps the row (restore it with `$log->restore()`), so evidence cannot be removed by accident through the application. Use `$log->forceDelete()` to remove a row permanently.

`AuthLogger` is also `MassPrunable`. Logs older than the `purge` number of days — soft-deleted ones included — are permanently removed by `model:prune`. Because `model:prune` only discovers models inside `app/Models`, pass the package model explicitly, e.g. in `routes/console.php`:

```php
use Illuminate\Support\Facades\Schedule;
use Siberfx\AuthenticationLogger\Models\AuthLogger;

Schedule::command('model:prune', ['--model' => [AuthLogger::class]])->daily();
```

Set `purge` to `null` to keep logs forever.

> Soft deletes protect against deletion through the application, not against someone with direct database access. Ship the [structured log](#logging) to an append-only store for tamper evidence.

## Health Check

```bash
php artisan auth-logger:check
```

Checks the model, the table and every required column, listener registration, notification templates, geoip availability, the queue connection, the log channel and level, fingerprint fields, the encryption key and the pruning query. It prints a table and exits with code `1` when a check fails, so you can run it in your deploy pipeline.

## Database Schema

| Column                 | Type          | Description                                    |
| ---------------------- | ------------- | ---------------------------------------------- |
| `id`                   | bigint        | Primary key.                                   |
| `authenticatable_type` | string        | Morph type of the user model.                  |
| `authenticatable_id`   | bigint        | Morph id of the user.                          |
| `ip_address`           | string(255)   | IPv4 / IPv6 address, or its encrypted value.   |
| `user_agent`           | text          | Sanitized browser user agent.                  |
| `device_fingerprint`   | string(64)    | Keyed hash identifying the device.             |
| `login_at`             | timestamp     | When the login attempt happened.               |
| `login_successful`     | boolean       | Whether the attempt succeeded.                 |
| `remembered`           | boolean       | "Remember me" login.                           |
| `suspicious`           | boolean       | Flagged by brute-force / impossible-travel detection. |
| `logout_at`            | timestamp     | When the session ended.                        |
| `cleared_by_user`      | boolean       | Ended through "log out other devices".         |
| `location`             | json          | Resolved geo location, if enabled.             |
| `anonymized_at`        | timestamp     | When personal data was anonymized.             |
| `deleted_at`           | timestamp     | Soft delete.                                   |

### Indexes

| Index                              | Columns                                                       | Serves                                   |
| ---------------------------------- | ------------------------------------------------------------- | ---------------------------------------- |
| `auth_logger_fingerprint_index`    | `authenticatable_type, authenticatable_id, device_fingerprint` | Known-device lookups on every login.     |
| `auth_logger_device_lookup_index`  | `authenticatable_type, authenticatable_id, login_successful, ip_address` | Legacy device lookups, similar devices. |
| `auth_logger_active_session_index` | `authenticatable_type, authenticatable_id, logout_at`          | Open-session lookups (logout, `active()`). |
| `auth_logger_login_status_index`   | `login_at, login_successful`                                   | Dashboards, `failed()` in a time range, pruning. |
| `auth_logger_ip_address_index`     | `ip_address`                                                   | Abuse investigations by IP (plaintext only). |
| (default)                          | `login_at`                                                     | Ordering and pruning.                    |

## Testing

```bash
composer test         # Pest
composer lint         # fix code style (Pint)
composer analyse      # PHPStan / Larastan
composer check        # lint:check + analyse + test
```

The suite is written with [Pest](https://pestphp.com) and runs on [Orchestra Testbench](https://github.com/orchestral/testbench) with an in-memory SQLite database and is executed in CI against **PHP 8.4 / 8.5** and **Laravel 12 / 13**, next to a code style and static analysis job.

## Upgrading from 8.x

1. Update the package: `composer require siberfx/authentication-logger:^9.0`.
2. **Publish and run the upgrade migration** (it adds the new columns and indexes and widens `ip_address`; it is idempotent):

   ```bash
   php artisan vendor:publish --tag="auth-logger-migrations"
   php artisan migrate
   ```

   Until it has run, writes fail; the listeners fail open, so users can still log in, but logins are not recorded.
3. If you published the config, merge the new sections (`strict`, `rate_limit`, `logging`, `security`, `device`, `logout`, `privacy`, `encryption`) from the package config.
4. Auth events are now logged to your default log channel. Choose a channel with `AUTH_LOGGER_LOG_CHANNEL` or disable with `AUTH_LOGGER_LOG_ENABLED=false`.
5. A logout without a matching open session no longer creates a record; set `logout.create_if_missing` to `true` for the old behaviour.
6. If you customised the mail views, re-publish them (or wrap client values with `AuthenticationLogger::escapeMarkdown()`).
7. If your app runs behind a proxy, [trust it](#behind-a-load-balancer-or-proxy-important) so the real client IP is logged.
8. Run `php artisan auth-logger:check`.

Existing logs keep working: devices recorded before 9.0 are still recognised by IP address and user agent, so users do not get a burst of new-device mails after the upgrade.

## Upgrading from 1.x

1. Require PHP 8.4+ and Laravel 12+.
2. Update publish tags: `authentication-log-*` → `auth-logger-*`.
3. In custom notifications, rename `$this->AuthLogger` to `$this->authLog`.
4. `previousLoginAt()` / `previousLoginIp()` now only consider **successful** logins.
5. Re-publish the views if you customised them — they now use `<x-mail::message>` and a shared `partials/details` view.
6. If you relied on pruning, schedule `model:prune` with the `--model` option as shown above.
7. Then follow [Upgrading from 8.x](#upgrading-from-8x).

## Changelog

Please see [CHANGELOG](CHANGELOG.md) for more information on what has changed recently.

## Credits

- [Selim Görmüş](https://github.com/siberfx)
- [All Contributors](https://github.com/siberfx/authentication-logger/contributors)

## License

The MIT License (MIT). Please see [License File](LICENSE.md) for more information.
