<?php

namespace Siberfx\AuthenticationLogger\Tests;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Monolog\Handler\TestHandler;
use Monolog\LogRecord;
use Orchestra\Testbench\TestCase as Orchestra;
use Siberfx\AuthenticationLogger\AuthenticationLoggerServiceProvider;
use Siberfx\AuthenticationLogger\Tests\Fixtures\User;

abstract class TestCase extends Orchestra
{
    use RefreshDatabase;

    protected function getPackageProviders($app): array
    {
        return [AuthenticationLoggerServiceProvider::class];
    }

    protected function defineEnvironment($app): void
    {
        $app['config']->set('database.default', 'testing');
        $app['config']->set('auth.providers.users.model', User::class);
        $app['config']->set('app.key', 'base64:'.base64_encode(str_repeat('k', 32)));
        $app['config']->set('cache.default', 'array');
        $app['config']->set('logging.channels.auth-test', [
            'driver' => 'monolog',
            'handler' => TestHandler::class,
        ]);
        $app['config']->set('auth-logger.logging.channel', 'auth-test');
    }

    protected function defineDatabaseMigrations(): void
    {
        Schema::create('users', function (Blueprint $table): void {
            $table->id();
            $table->string('name');
            $table->string('email');
            $table->string('password');
            $table->timestamps();
        });

        (require __DIR__.'/../database/migrations/create_authentication_log_table.php')->up();
        (require __DIR__.'/../database/migrations/upgrade_authentication_log_table_to_v9.php')->up();
    }

    protected function tearDown(): void
    {
        Request::setTrustedProxies([], Request::HEADER_X_FORWARDED_FOR);

        parent::tearDown();
    }

    protected function createUser(array $attributes = []): User
    {
        return User::create([
            'name' => 'Jane Doe',
            'email' => 'jane@example.com',
            'password' => bcrypt('secret'),
            ...$attributes,
        ]);
    }

    /**
     * Make the given request the current one, as the listeners will see it.
     *
     * @param  array<string, string>  $headers
     */
    protected function withRequest(string $ip = '127.0.0.1', ?string $userAgent = 'Mozilla/5.0 (Test)', array $headers = [], array $input = []): Request
    {
        $server = ['REMOTE_ADDR' => $ip];

        if ($userAgent !== null) {
            $server['HTTP_USER_AGENT'] = $userAgent;
        }

        foreach ($headers as $name => $value) {
            $server['HTTP_'.strtoupper(str_replace('-', '_', $name))] = $value;
        }

        $request = Request::create('/login', 'POST', $input, [], [], $server);
        $this->app->instance('request', $request);

        return $request;
    }

    /**
     * Structured log records written by the package, optionally filtered by event.
     *
     * @return list<LogRecord>
     */
    protected function logRecords(?string $event = null): array
    {
        /** @var TestHandler $handler */
        $handler = Log::channel('auth-test')->getLogger()->getHandlers()[0];

        return array_values(array_filter(
            $handler->getRecords(),
            fn (LogRecord $record) => $event === null || $record->message === "auth-logger.{$event}",
        ));
    }
}
