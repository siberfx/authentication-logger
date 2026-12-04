<?php

namespace Siberfx\AuthenticationLogger\Console;

use Illuminate\Console\Command;
use Siberfx\AuthenticationLogger\AuthenticationLogger;
use Symfony\Component\Console\Attribute\AsCommand;

#[AsCommand(name: 'auth-logger:anonymize', description: 'Anonymize the personal data of old authentication logs')]
class AnonymizeCommand extends Command
{
    protected $signature = 'auth-logger:anonymize
                            {--days= : Anonymize logs older than this many days (default: privacy.anonymize_after_days)}';

    protected $description = 'Anonymize the personal data of old authentication logs';

    public function handle(): int
    {
        $days = $this->option('days') ?? config('auth-logger.privacy.anonymize_after_days');

        if (! is_numeric($days) || (int) $days < 0) {
            $this->components->error('Pass --days or set privacy.anonymize_after_days (AUTH_LOGGER_ANONYMIZE_AFTER_DAYS).');

            return self::FAILURE;
        }

        $model = AuthenticationLogger::model();
        $count = $model::anonymizeOldLogs((int) $days);

        $this->components->info("Anonymized {$count} log(s) older than {$days} days.");

        return self::SUCCESS;
    }
}
