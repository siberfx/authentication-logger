<?php

namespace Siberfx\AuthenticationLogger\Console;

use Illuminate\Console\Command;
use Illuminate\Notifications\Notification;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Schema;
use Siberfx\AuthenticationLogger\AuthenticationLogger;
use Siberfx\AuthenticationLogger\AuthenticationLoggerServiceProvider;
use Siberfx\AuthenticationLogger\Models\AuthLogger;
use Symfony\Component\Console\Attribute\AsCommand;
use Throwable;

#[AsCommand(name: 'auth-logger:check', description: 'Verify that the authentication logger is installed and configured correctly')]
class CheckCommand extends Command
{
    protected $signature = 'auth-logger:check';

    protected $description = 'Verify that the authentication logger is installed and configured correctly';

    /**
     * Columns the current version of the package writes to.
     */
    public const array REQUIRED_COLUMNS = [
        'id', 'authenticatable_type', 'authenticatable_id', 'ip_address', 'user_agent',
        'device_fingerprint', 'login_at', 'login_successful', 'remembered', 'suspicious',
        'logout_at', 'cleared_by_user', 'location', 'anonymized_at', 'deleted_at',
    ];

    private const array FINGERPRINT_FIELDS = ['ip', 'user_agent', 'accept_language'];

    /** @var list<array{0: string, 1: string, 2: string}> */
    private array $results = [];

    public function handle(): int
    {
        $this->checkModel();
        $this->checkTable();
        $this->checkListeners();
        $this->checkNotifications();
        $this->checkLogging();
        $this->checkDevice();
        $this->checkEncryption();
        $this->checkPurge();

        $this->table(['Check', 'Status', 'Details'], array_map(
            fn (array $row) => [$row[0], match ($row[1]) {
                'ok' => '<info>OK</info>',
                'warn' => '<comment>WARN</comment>',
                default => '<error>FAIL</error>',
            }, $row[2]],
            $this->results,
        ));

        $failures = count(array_filter($this->results, fn (array $row) => $row[1] === 'fail'));

        if ($failures > 0) {
            $this->components->error("{$failures} check(s) failed.");

            return self::FAILURE;
        }

        $this->components->info('The authentication logger is ready.');

        return self::SUCCESS;
    }

    private function checkModel(): void
    {
        $model = config('auth-logger.model') ?? AuthLogger::class;

        is_string($model) && class_exists($model) && is_a($model, AuthLogger::class, true)
            ? $this->passed('Model', $model)
            : $this->failed('Model', 'auth-logger.model must be AuthLogger or a subclass of it.');
    }

    private function checkTable(): void
    {
        $table = (string) config('auth-logger.table_name', 'auth_logger');

        try {
            $connection = (new (AuthenticationLogger::model()))->getConnectionName();
            $schema = Schema::connection($connection);

            if (! $schema->hasTable($table)) {
                $this->failed('Table', "Table [{$table}] does not exist. Publish and run the migrations.");

                return;
            }

            $missing = array_diff(self::REQUIRED_COLUMNS, $schema->getColumnListing($table));

            $missing === []
                ? $this->passed('Table', "[{$table}] has every required column.")
                : $this->failed('Table', 'Missing column(s): '.implode(', ', $missing).'. Publish and run the upgrade migration.');
        } catch (Throwable $e) {
            $this->failed('Table', 'Database unreachable: '.$e->getMessage());
        }
    }

    private function checkListeners(): void
    {
        foreach (AuthenticationLoggerServiceProvider::LISTENERS as $key => [$event, $listener]) {
            if (! config("auth-logger.listeners.{$key}", true)) {
                $this->caution("Listener: {$key}", 'Disabled in config.');

                continue;
            }

            $registered = collect(Event::getRawListeners()[$event] ?? [])
                ->contains(fn ($registered) => $registered === $listener || (is_array($registered) && ($registered[0] ?? null) === $listener));

            $registered
                ? $this->passed("Listener: {$key}", $listener)
                : $this->failed("Listener: {$key}", "{$listener} is not registered for {$event}.");
        }
    }

    private function checkNotifications(): void
    {
        foreach (['new-device', 'failed-login'] as $type) {
            $template = config("auth-logger.notifications.{$type}.template");

            if (! is_string($template) || ! class_exists($template) || ! is_a($template, Notification::class, true)) {
                $this->failed("Notification: {$type}", 'template must be a Notification class.');

                continue;
            }

            $this->passed("Notification: {$type}", $template.(config("auth-logger.notifications.{$type}.enabled") ? '' : ' (disabled)'));

            if (config("auth-logger.notifications.{$type}.location") && ! function_exists('geoip')) {
                $this->failed("GeoIP: {$type}", 'location is enabled but torann/geoip is not installed.');
            }
        }

        if (config('auth-logger.security.impossible_travel.enabled')
            && (! config('auth-logger.notifications.new-device.location') || ! function_exists('geoip'))) {
            $this->failed('Impossible travel', 'Requires torann/geoip and notifications.new-device.location.');
        }

        if (config('queue.default') === 'sync') {
            $this->caution('Queue', 'The "sync" queue sends notifications during the login request. Use a real queue in production.');
        } else {
            $this->passed('Queue', 'Notifications are queued on ['.config('queue.default').'].');
        }
    }

    private function checkLogging(): void
    {
        if (! config('auth-logger.logging.enabled', true)) {
            $this->caution('Logging', 'Structured logging is disabled.');

            return;
        }

        $channel = config('auth-logger.logging.channel');

        if ($channel !== null && $channel !== '' && config("logging.channels.{$channel}") === null) {
            $this->failed('Logging', "Log channel [{$channel}] is not defined in config/logging.php.");

            return;
        }

        $level = config('auth-logger.logging.level');

        if (AuthenticationLogger::level($level) !== strtolower((string) $level)) {
            $this->failed('Logging', "Invalid log level [{$level}].");

            return;
        }

        $this->passed('Logging', 'Channel ['.($channel ?: config('logging.default')).'] at level ['.$level.'].');
    }

    private function checkDevice(): void
    {
        $invalid = array_filter(
            (array) config('auth-logger.device.fingerprint_fields', []),
            fn ($field) => ! is_string($field) || ! (in_array($field, self::FINGERPRINT_FIELDS, true)
                || preg_match('/^(header|input):.+$/', $field) === 1),
        );

        if ((array) config('auth-logger.device.fingerprint_fields', []) === []) {
            $this->failed('Device fingerprint', 'device.fingerprint_fields must not be empty.');
        } elseif ($invalid !== []) {
            $this->failed('Device fingerprint', 'Unknown field(s): '.implode(', ', array_map('strval', $invalid)));
        } else {
            $this->passed('Device fingerprint', implode(', ', (array) config('auth-logger.device.fingerprint_fields')));
        }
    }

    private function checkEncryption(): void
    {
        if (! config('auth-logger.encryption.encrypt_ip')) {
            return;
        }

        empty(config('app.key'))
            ? $this->failed('Encryption', 'encrypt_ip needs an application key (APP_KEY).')
            : $this->passed('Encryption', 'IP addresses are encrypted at rest.');
    }

    private function checkPurge(): void
    {
        $days = config('auth-logger.purge');

        if ($days !== null && $days !== '' && (! is_numeric($days) || (int) $days < 1)) {
            $this->failed('Pruning', 'purge must be null or a positive number of days.');

            return;
        }

        try {
            $model = AuthenticationLogger::model();
            (new $model)->prunable()->toRawSql();

            $this->passed('Pruning', $days === null || $days === '' ? 'Logs are kept forever.' : "Logs older than {$days} days are pruned.");
        } catch (Throwable $e) {
            $this->failed('Pruning', $e->getMessage());
        }
    }

    private function passed(string $check, string $details): void
    {
        $this->results[] = [$check, 'ok', $details];
    }

    private function caution(string $check, string $details): void
    {
        $this->results[] = [$check, 'warn', $details];
    }

    private function failed(string $check, string $details): void
    {
        $this->results[] = [$check, 'fail', $details];
    }
}
