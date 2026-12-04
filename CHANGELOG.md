# Changelog

All notable changes to `Authentication Logger` will be documented in this file.

## 9.0.0 - 2026-12-04

Security, stability and logging release. Requires PHP 8.4 or 8.5 and Laravel 12 or 13.
**Existing installations must publish and run the new upgrade migration** (see the README upgrade guide).

### Security
- **IP spoofing:** the client IP is resolved through `AuthenticationLogger::resolveTrustedIp()`, which only honours `X-Forwarded-For` from trusted proxies and discards invalid addresses.
- **Notification bombing:** failed-login notifications are rate limited per account (`notifications.failed-login.rate_limit`, default 3 per 60 minutes). Suppressed notifications are logged.
- **Stored XSS / mail injection:** user agents are sanitized on write (markup and control characters stripped, capped at `device.user_agent_max_length`, default 500). The mail views escape Markdown in client-controlled values, so a crafted user agent or account name can no longer inject links into security mails.
- **Brute-force detection:** failed logins are counted per IP address (unknown accounts included) and per account (`security.brute_force`). Attempts over the threshold are flagged `suspicious`, logged at `critical` level once, and skip the notification.
- **Impossible-travel detection** (opt-in, `security.impossible_travel`): a login whose location is too far from the previous one for the elapsed time is flagged `suspicious` and logged at `critical` level.
- **Encryption at rest** (opt-in, `encryption.encrypt_ip`): IP addresses are encrypted with the application key through the new `EncryptedIp` cast. Existing plaintext rows stay readable; `AuthLogger::findByIp()` searches encrypted values.
- **GDPR:** optional IP anonymization on write (`privacy.ip_anonymize`, configurable IPv4/IPv6 prefixes) and a separate personal-data retention period (`privacy.anonymize_after_days`) applied by `php artisan auth-logger:anonymize` / `AuthLogger::anonymizeOldLogs()`.
- **Audit-trail protection:** `AuthLogger` uses `SoftDeletes`; deleted logs are kept until they age out of the `purge` window.

### Added
- Structured logging of every auth event to a configurable channel (`logging` config section, `AuthenticationLogger::logEvent()`), with per-event toggles, a configurable level and correlation ids (`X-Correlation-ID`).
- `strict` option: rethrow listener errors instead of failing open.
- `php artisan auth-logger:check` health check (config, table and columns, listeners, geoip, queue, logging channel, encryption key, pruning). Exits with 1 on failure for CI/CD.
- `php artisan auth-logger:anonymize {--days=}`.
- Configurable device fingerprint (`device.fingerprint_fields`: `ip`, `user_agent`, `accept_language`, `header:<Name>`, `input:<field>`), stored as a keyed hash in `device_fingerprint`.
- Similar-device matching (opt-in, `device.similar_matching`): same IP or same user agent as a known device logs a warning instead of sending the new-device notification.
- `remembered` column recording "remember me" logins.
- `suspicious`, `device_fingerprint`, `anonymized_at` and `deleted_at` columns, plus indexes on `(login_at, login_successful)`, `(authenticatable, logout_at)`, `(authenticatable, device_fingerprint)` and `ip_address`.
- `upgrade_authentication_log_table_to_v9` migration that brings existing tables up to date (idempotent, no-op on fresh installs).
- Model API: `suspicious()`, `active()` and `forDevice()` scopes, `isSuspicious()`, `city` / `region` / `country` / `country_code` accessors, `findByIp()`, `anonymizeOldLogs()`.
- `<x-auth-logger::log-table>` Blade component for dashboards (published with `auth-logger-views`).
- Factory `suspicious()` and `remembered()` states.
- PHPStan (Larastan, level 5) and Pint configuration, `composer lint`, `lint:check`, `analyse` and `check` scripts, and a CI quality job.
- The test suite is converted to [Pest](https://pestphp.com) 4 (63 tests), with new tests covering every item above and the edge cases (null user, missing request, failing notification, broken database, transaction rollback, soft-delete pruning, legacy-table upgrade). `composer test` runs Pest.

### Changed (breaking)
- New columns are required: publish and run the upgrade migration before deploying.
- The `ip_address` column is widened to 255 characters, to hold encrypted values.
- A logout that cannot be matched to an open session of the same device no longer creates a "logout without login" record. Set `logout.create_if_missing` to keep the old behaviour.
- Logout and "log out other devices" only consider open sessions (`logout_at IS NULL`).
- Auth events are now also written to the log (default channel, `info` level). Set `AUTH_LOGGER_LOG_ENABLED=false` or choose a dedicated `AUTH_LOGGER_LOG_CHANNEL`.
- Listeners fail open: errors are reported and logged instead of interrupting the login (see `strict`).
- A failing notification no longer throws; it is reported and logged and the log row is kept.
- `model:prune` permanently deletes soft-deleted logs too, and now also prunes logout-only rows (`login_at` null) by their `logout_at`.
- Listeners extend the new `AuthenticationListener` base class and accept an optional `Request`.
- Re-publish customised mail views to get Markdown escaping.

### Fixed
- Logout-only rows with a null `login_at` were never pruned.
- Failed logins against unknown accounts were invisible; they are now logged and count towards brute-force detection.

## 8.0.0 - 2026-10-26

Requires PHP 8.4 or 8.5 and Laravel 12 or 13.

### Added
- `AuthLogger` is `MassPrunable`, honouring the `purge` config (was documented but never implemented).
- `successful()`, `failed()` and `fromDevice()` query scopes (`#[Scope]` attribute).
- `latestAuthentication()` relation (`latestOfMany`) for N+1-free listings.
- `model` config option to swap the Eloquent model, and `listeners` toggles per auth event.
- `toArray()` on notifications so the `database`/`broadcast` channels work.
- Abstract `AuthenticationNotification` base class for custom templates.
- Useful factory definition with `failed()` / `loggedOut()` states.
- Composite `(authenticatable, login_successful, ip_address)` index on the log table for faster device lookups.
- Tests for config toggles, custom model/template, missing geoip and models without the trait.
- Test suite (Orchestra Testbench) and a PHP 8.4/8.5 × Laravel 12/13 CI matrix.

### Fixed
- Mail views and JSON translations were never registered, so notifications could not render.
- Failed-login mail passed the account name as a string while the view read `->email`.
- `{{ $location['state'], 'Unknown State' }}` Blade typo, and undefined `default` key access.
- `geoip()` fatal error when `torann/geoip` was not installed; lookups are now guarded.
- Failed-login location used the `new-device` location setting.
- Listeners crashed for authenticatable models without the `AuthenticationLoggable` trait.
- "Log out other devices" ran one query per log; it is now a single update and keeps existing logout times.
- README referenced a non-existent service provider and publish tags.

### Changed (breaking)
- Publish tags are now `auth-logger-config`, `auth-logger-migrations`, `auth-logger-views`, `auth-logger-translations`. Migrations are published with a timestamp.
- The notification property `$AuthLogger` was renamed to the read-only `$authLog`.
- `previousLoginAt()` / `previousLoginIp()` only consider successful logins.
- Listeners are `readonly` classes, and trait methods declare return types.
- Mail views use `<x-mail::message>` components with a shared details partial.

## 1.0.0 - 2021-10-10
