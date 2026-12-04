<?php

use Illuminate\Auth\Events\Login;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Blade;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Siberfx\AuthenticationLogger\Console\CheckCommand;
use Siberfx\AuthenticationLogger\Models\AuthLogger;

it('records remember-me logins (AUTH-17)', function () {
    $user = $this->createUser();

    event(new Login('web', $user, true));
    $this->travel(1)->minute();
    event(new Login('web', $user, false));

    expect($user->authentications()->pluck('remembered')->all())->toBe([false, true]);
});

it('exposes location accessors (AUTH-18)', function () {
    $log = new AuthLogger(['location' => [
        'city' => 'Amsterdam', 'state' => 'NH', 'state_name' => 'North Holland',
        'country' => 'Netherlands', 'iso_code' => 'NL', 'default' => false,
    ]]);

    expect($log)
        ->city->toBe('Amsterdam')
        ->region->toBe('North Holland')
        ->country->toBe('Netherlands')
        ->country_code->toBe('NL')
        ->and((new AuthLogger(['location' => ['city' => 'New Haven', 'default' => true]]))->city)->toBeNull()
        ->and((new AuthLogger)->country)->toBeNull();
});

it('renders the log table component with escaped values (AUTH-19)', function () {
    $user = $this->createUser();
    $log = AuthLogger::factory()->for($user, 'authenticatable')->suspicious()->create([
        'location' => ['city' => 'Amsterdam', 'country' => 'Netherlands'],
    ]);
    $log->setRawAttributes([...$log->getAttributes(), 'user_agent' => '<script>alert(1)</script>']);

    expect(Blade::render('<x-auth-logger::log-table :logs="$logs" show-user />', ['logs' => collect([$log])]))
        ->not->toContain('<script>')
        ->toContain('&lt;script&gt;')
        ->toContain('Amsterdam, Netherlands')
        ->toContain('Suspicious')
        ->toContain($user->email)
        ->and(Blade::render('<x-auth-logger::log-table :logs="[]" />'))->toContain('No authentication activity yet.');
});

describe('schema (AUTH-10)', function () {
    it('has the lookup indexes', function (string $index) {
        expect(Schema::hasIndex('auth_logger', $index))->toBeTrue();
    })->with([
        'auth_logger_device_lookup_index',
        'auth_logger_fingerprint_index',
        'auth_logger_active_session_index',
        'auth_logger_login_status_index',
        'auth_logger_ip_address_index',
    ]);

    it('brings a legacy table up to date with the upgrade migration', function () {
        Schema::drop('auth_logger');
        Schema::create('auth_logger', function (Blueprint $table): void {
            $table->id();
            $table->morphs('authenticatable');
            $table->ipAddress()->nullable();
            $table->text('user_agent')->nullable();
            $table->timestamp('login_at')->nullable()->index();
            $table->boolean('login_successful')->default(false);
            $table->timestamp('logout_at')->nullable();
            $table->boolean('cleared_by_user')->default(false);
            $table->json('location')->nullable();
        });
        DB::table('auth_logger')->insert([
            'authenticatable_type' => 'user', 'authenticatable_id' => 1,
            'ip_address' => '192.0.2.1', 'login_at' => now(), 'login_successful' => true,
        ]);

        $migration = require __DIR__.'/../database/migrations/upgrade_authentication_log_table_to_v9.php';
        $migration->up();
        $migration->up(); // idempotent

        expect(array_diff(CheckCommand::REQUIRED_COLUMNS, Schema::getColumnListing('auth_logger')))->toBe([])
            ->and(Schema::hasIndex('auth_logger', 'auth_logger_fingerprint_index'))->toBeTrue()
            ->and(DB::table('auth_logger')->value('ip_address'))->toBe('192.0.2.1');

        $migration->down();

        expect(Schema::hasColumn('auth_logger', 'device_fingerprint'))->toBeFalse()
            ->and(DB::table('auth_logger')->count())->toBe(1);
    });
});

describe('health check (AUTH-11)', function () {
    it('passes on a correct installation', function () {
        $this->artisan('auth-logger:check')
            ->expectsOutputToContain('The authentication logger is ready.')
            ->assertSuccessful();
    });

    it('fails when the table is missing', function () {
        Schema::drop('auth_logger');

        $this->artisan('auth-logger:check')->assertFailed();
    });

    it('fails on an undefined log channel', function () {
        config()->set('auth-logger.logging.channel', 'does-not-exist');

        $this->artisan('auth-logger:check')
            ->expectsOutputToContain('does-not-exist')
            ->assertFailed();
    });

    it('fails when location is enabled without geoip', function () {
        config()->set('auth-logger.notifications.failed-login.location', true);

        $this->artisan('auth-logger:check')->assertFailed();
    });
});
