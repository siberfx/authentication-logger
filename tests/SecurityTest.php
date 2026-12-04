<?php

use Illuminate\Auth\Events\Failed;
use Illuminate\Auth\Events\Login;
use Illuminate\Auth\Events\Logout;
use Illuminate\Database\QueryException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Schema;
use Monolog\Level;
use Siberfx\AuthenticationLogger\AuthenticationLogger;
use Siberfx\AuthenticationLogger\Listeners\LoginListener;
use Siberfx\AuthenticationLogger\Models\AuthLogger;
use Siberfx\AuthenticationLogger\Notifications\FailedLogin;
use Siberfx\AuthenticationLogger\Notifications\NewDevice;
use Siberfx\AuthenticationLogger\Support\SecurityMonitor;
use Siberfx\AuthenticationLogger\Tests\Fixtures\ExplodingNotification;

describe('IP resolution (AUTH-01)', function () {
    it('ignores a spoofed forwarded-for header from an untrusted proxy', function () {
        $user = $this->createUser();
        $this->withRequest('10.1.1.1', headers: ['X-Forwarded-For' => '6.6.6.6']);

        event(new Login('web', $user, false));

        expect($user->authentications()->sole()->ip_address)->toBe('10.1.1.1');
    });

    it('uses the forwarded-for header from a trusted proxy', function () {
        $user = $this->createUser();
        Request::setTrustedProxies(['10.1.1.1'], Request::HEADER_X_FORWARDED_FOR);
        $this->withRequest('10.1.1.1', headers: ['X-Forwarded-For' => '203.0.113.9']);

        event(new Login('web', $user, false));

        expect($user->authentications()->sole()->ip_address)->toBe('203.0.113.9');
    });

    it('discards invalid ip addresses', function () {
        $request = Request::create('/', 'GET', server: ['REMOTE_ADDR' => 'not-an-ip']);

        expect(AuthenticationLogger::resolveTrustedIp($request))->toBeNull()
            ->and(AuthenticationLogger::resolveTrustedIp(null))->toBeNull();
    });
});

describe('notification rate limiting (AUTH-02)', function () {
    it('rate limits failed-login notifications per account', function () {
        Notification::fake();
        $user = $this->createUser();

        foreach (range(1, 5) as $i) {
            $this->withRequest("198.51.100.{$i}");
            event(new Failed('web', $user, []));
        }

        expect($user->authentications()->failed()->count())->toBe(5);
        Notification::assertSentToTimes($user, FailedLogin::class, 3);

        $suppressed = $this->logRecords('notification_suppressed');
        expect($suppressed)->toHaveCount(2)
            ->and($suppressed[0]->context['reason'])->toBe('rate_limit');
    });

    it('can be disabled', function () {
        Notification::fake();
        config()->set('auth-logger.notifications.failed-login.rate_limit.enabled', false);
        $user = $this->createUser();

        foreach (range(1, 5) as $i) {
            event(new Failed('web', $user, []));
        }

        Notification::assertSentToTimes($user, FailedLogin::class, 5);
    });
});

describe('user agent sanitizing (AUTH-03)', function () {
    it('sanitizes and truncates the user agent on write', function () {
        $user = $this->createUser();
        $this->withRequest(userAgent: "<script>alert(1)</script>Mozilla\x07/5.0 ".str_repeat('a', 1000));

        event(new Login('web', $user, false));

        $agent = $user->authentications()->sole()->user_agent;
        expect($agent)
            ->not->toContain('<script>')
            ->toStartWith('alert(1)Mozilla /5.0')
            ->and(mb_strlen($agent))->toBe(500);
    });

    it('escapes html and markdown from client values in the mails', function () {
        $user = $this->createUser(['name' => '[Verify](https://evil.test)']);
        $log = AuthLogger::factory()->for($user, 'authenticatable')->create();
        $log->setRawAttributes([...$log->getAttributes(), 'user_agent' => '<script>alert(1)</script> [Reset password](https://evil.test)']);

        expect((string) (new FailedLogin($log))->toMail($user)->render())
            ->not->toContain('<script>alert(1)</script>')
            ->not->toContain('href="https://evil.test"')
            ->toContain('[Reset password]');
    });
});

describe('structured logging (AUTH-04 / AUTH-08)', function () {
    it('writes structured entries to the configured channel', function () {
        $user = $this->createUser();
        $this->withRequest('192.0.2.10', headers: ['X-Correlation-ID' => 'req-123']);

        event(new Login('web', $user, true));
        event(new Logout('web', $user));

        [$login] = $this->logRecords('login');

        expect($login->level)->toBe(Level::Info)
            ->and($login->context)->toMatchArray([
                'event' => 'login',
                'user_id' => $user->id,
                'guard' => 'web',
                'ip_address' => '192.0.2.10',
                'correlation_id' => 'req-123',
                'remembered' => true,
            ])
            ->and($this->logRecords('logout'))->toHaveCount(1);
    });

    it('can be switched off per event or globally', function () {
        $user = $this->createUser();
        config()->set('auth-logger.logging.log_successful_logins', false);

        event(new Login('web', $user, false));
        event(new Failed('web', $user, []));

        expect($this->logRecords('login'))->toHaveCount(0)
            ->and($this->logRecords('failed'))->toHaveCount(1);

        config()->set('auth-logger.logging.enabled', false);
        event(new Failed('web', $user, []));

        expect($this->logRecords('failed'))->toHaveCount(1);
    });

    it('fails open when the log cannot be written', function () {
        $user = $this->createUser();
        Schema::drop('auth_logger');

        event(new Login('web', $user, false));

        [$record] = $this->logRecords('listener_failed');
        expect($record->level)->toBe(Level::Error)
            ->and($record->context['failed_event'])->toBe('login');
    });

    it('rethrows listener errors in strict mode', function () {
        config()->set('auth-logger.strict', true);
        $user = $this->createUser();
        Schema::drop('auth_logger');

        event(new Login('web', $user, false));
    })->throws(QueryException::class);
});

describe('transactions (AUTH-05)', function () {
    it('keeps the log and reports a failing notification', function () {
        config()->set('auth-logger.notifications.failed-login.template', ExplodingNotification::class);
        $user = $this->createUser();

        event(new Failed('web', $user, []));

        expect($user->authentications()->failed()->count())->toBe(1);

        [$record] = $this->logRecords('notification_failed');
        expect($record->level)->toBe(Level::Error)
            ->and($record->context['error'])->toBe('Mail server unavailable');
    });

    it('rolls the log write back with the transaction', function () {
        $user = $this->createUser();

        try {
            AuthenticationLogger::transaction(function () use ($user): void {
                $user->authentications()->create(['login_at' => now(), 'login_successful' => true]);

                throw new RuntimeException('boom');
            });
        } catch (RuntimeException) {
        }

        expect($user->authentications()->count())->toBe(0);
    });
});

describe('soft deletes and pruning (AUTH-06)', function () {
    it('soft deletes logs and can restore them', function () {
        $user = $this->createUser();
        $log = AuthLogger::factory()->for($user, 'authenticatable')->create();

        $log->delete();

        $this->assertSoftDeleted($log);
        expect($user->authentications()->count())->toBe(0)
            ->and(AuthLogger::withTrashed()->count())->toBe(1);

        $log->restore();
        expect($user->authentications()->count())->toBe(1);
    });

    it('permanently prunes old logs including soft-deleted ones', function () {
        $user = $this->createUser();
        $factory = AuthLogger::factory()->for($user, 'authenticatable');
        $old = $factory->create(['login_at' => now()->subDays(61)]);
        $oldTrashed = tap($factory->create(['login_at' => now()->subDays(90)]))->delete();
        $orphan = $factory->create(['login_at' => null, 'logout_at' => now()->subDays(70)]);
        $recentTrashed = tap($factory->create(['login_at' => now()->subDays(5)]))->delete();

        $this->artisan('model:prune', ['--model' => AuthLogger::class])->assertSuccessful();

        expect(AuthLogger::withTrashed()->whereKey([$old->id, $oldTrashed->id, $orphan->id])->count())->toBe(0)
            ->and(AuthLogger::withTrashed()->whereKey($recentTrashed->id)->exists())->toBeTrue();
    });

    it('prunes nothing when purge is null', function () {
        config()->set('auth-logger.purge', null);
        $user = $this->createUser();
        AuthLogger::factory()->for($user, 'authenticatable')->create(['login_at' => now()->subYears(5)]);

        $this->artisan('model:prune', ['--model' => AuthLogger::class])->assertSuccessful();

        expect(AuthLogger::count())->toBe(1);
    });
});

describe('anomaly detection (AUTH-07)', function () {
    it('flags brute-force attempts and skips their notifications', function () {
        Notification::fake();
        config()->set('auth-logger.security.brute_force.max_attempts_per_ip', 3);
        config()->set('auth-logger.notifications.failed-login.rate_limit.max_attempts', 100);
        $user = $this->createUser();
        $this->withRequest('198.51.100.66');

        foreach (range(1, 5) as $i) {
            event(new Failed('web', $user, []));
        }

        expect(AuthLogger::suspicious()->count())->toBe(2)
            ->and(AuthLogger::query()->latest('id')->first()->isSuspicious())->toBeTrue();
        Notification::assertSentToTimes($user, FailedLogin::class, 3);

        $detections = $this->logRecords('brute_force_detected');
        expect($detections)->toHaveCount(1)
            ->and($detections[0]->level)->toBe(Level::Critical)
            ->and($detections[0]->context['ip_attempts'])->toBe(4);
    });

    it('counts failures against unknown accounts', function () {
        config()->set('auth-logger.security.brute_force.max_attempts_per_ip', 3);
        $this->withRequest('198.51.100.77');

        foreach (range(1, 4) as $i) {
            event(new Failed('web', null, ['email' => "user{$i}@example.com"]));
        }

        expect(AuthLogger::count())->toBe(0)
            ->and($this->logRecords('failed'))->toHaveCount(4)
            ->and($this->logRecords('failed')[0]->context['known_user'])->toBeFalse()
            ->and($this->logRecords('brute_force_detected'))->toHaveCount(1);
    });

    it('detects impossible travel', function () {
        config()->set('auth-logger.security.impossible_travel.enabled', true);
        $user = $this->createUser();
        AuthLogger::factory()->for($user, 'authenticatable')->create([
            'login_at' => now()->subHour(),
            'location' => ['city' => 'Amsterdam', 'lat' => 52.37, 'lon' => 4.89, 'default' => false],
        ]);

        $newYork = ['city' => 'New York', 'lat' => 40.71, 'lon' => -74.01, 'default' => false];
        $utrecht = ['city' => 'Utrecht', 'lat' => 52.09, 'lon' => 5.12, 'default' => false];

        expect(SecurityMonitor::detectImpossibleTravel($user, $newYork, now()))
            ->not->toBeNull()
            ->distance_km->toBeGreaterThan(5000)
            ->and(SecurityMonitor::detectImpossibleTravel($user, $utrecht, now()))->toBeNull()
            ->and(SecurityMonitor::detectImpossibleTravel($user, [...$newYork, 'default' => true], now()))->toBeNull();

        config()->set('auth-logger.security.impossible_travel.enabled', false);
        expect(SecurityMonitor::detectImpossibleTravel($user, $newYork, now()))->toBeNull();
    });
});

describe('edge cases (AUTH-13)', function () {
    it('works without an injected request', function () {
        $user = $this->createUser();
        $this->app->offsetUnset('request');

        (new LoginListener)->handle(new Login('web', $user, false));

        expect($user->authentications()->sole())
            ->ip_address->toBeNull()
            ->user_agent->toBeNull();
    });
});

describe('logout records (AUTH-14)', function () {
    it('creates no record for a logout without a matching session', function () {
        $user = $this->createUser();

        event(new Logout('web', $user));

        expect(AuthLogger::count())->toBe(0)
            ->and($this->logRecords('logout_without_session'))->toHaveCount(1);
    });

    it('can create a logout-only record', function () {
        config()->set('auth-logger.logout.create_if_missing', true);
        $user = $this->createUser();

        event(new Logout('web', $user));

        expect($user->authentications()->sole())
            ->login_at->toBeNull()
            ->login_successful->toBeFalse()
            ->logout_at->not->toBeNull();
    });
});

describe('device fingerprinting (AUTH-15)', function () {
    beforeEach(function () {
        Notification::fake();
        config()->set('auth-logger.notifications.new-device.enabled', true);
        $this->user = $this->createUser(['created_at' => now()->subDay()]);
    });

    it('uses the configured fingerprint fields', function () {
        config()->set('auth-logger.device.fingerprint_fields', ['ip', 'user_agent', 'accept_language', 'input:screen']);

        $login = function (string $screen) {
            $this->withRequest(headers: ['Accept-Language' => 'nl-NL'], input: ['screen' => $screen]);
            event(new Login('web', $this->user, false));
        };

        $login('1920x1080');
        $login('1920x1080');
        Notification::assertSentToTimes($this->user, NewDevice::class, 1);

        $login('390x844');
        Notification::assertSentToTimes($this->user, NewDevice::class, 2);
    });

    it('logs similar devices without notifying', function () {
        config()->set('auth-logger.device.similar_matching', true);

        $this->withRequest('192.0.2.1', 'Mozilla/5.0 (Phone)');
        event(new Login('web', $this->user, false));

        $this->withRequest('192.0.2.200', 'Mozilla/5.0 (Phone)');
        event(new Login('web', $this->user, false));

        Notification::assertSentToTimes($this->user, NewDevice::class, 1);
        expect($this->logRecords('similar_device'))->toHaveCount(1)
            ->and($this->logRecords('similar_device')[0]->level)->toBe(Level::Warning);
    });

    it('still recognises logs without a fingerprint after upgrading', function () {
        AuthLogger::factory()->for($this->user, 'authenticatable')->create([
            'ip_address' => '192.0.2.5',
            'user_agent' => 'Mozilla/5.0 (Legacy)',
            'device_fingerprint' => null,
        ]);

        $this->withRequest('192.0.2.5', 'Mozilla/5.0 (Legacy)');
        event(new Login('web', $this->user, false));

        Notification::assertNothingSent();
    });
});

describe('privacy (AUTH-09)', function () {
    it('anonymizes ip addresses when enabled', function () {
        config()->set('auth-logger.privacy.ip_anonymize', true);
        $user = $this->createUser();

        $this->withRequest('203.0.113.77');
        event(new Login('web', $user, false));
        $this->withRequest('2001:db8:85a3:8d3:1319:8a2e:370:7348');
        event(new Login('web', $user, false));

        expect($user->authentications()->pluck('ip_address')->all())
            ->toEqualCanonicalizing(['203.0.0.0', '2001:db8:85a3:8d3::']);
    });

    it('masks ip addresses with the given prefix', function (string $ip, ?int $v4, ?int $v6, string $expected) {
        expect(AuthenticationLogger::maskIp($ip, $v4, $v6))->toBe($expected);
    })->with([
        'ipv4 /24' => ['192.168.1.77', 24, null, '192.168.1.0'],
        'ipv4 /16' => ['192.168.1.77', 16, null, '192.168.0.0'],
        'ipv6 /32' => ['2001:db8:1:2::1', null, 32, '2001:db8::'],
        'invalid' => ['nope', null, null, 'nope'],
    ]);

    it('anonymizes old logs', function () {
        $user = $this->createUser();
        $factory = AuthLogger::factory()->for($user, 'authenticatable');
        $old = $factory->create([
            'ip_address' => '203.0.113.77',
            'device_fingerprint' => str_repeat('a', 64),
            'login_at' => now()->subDays(40),
            'location' => ['city' => 'Amsterdam', 'country' => 'Netherlands', 'iso_code' => 'NL', 'lat' => 52.3],
        ]);
        $recent = $factory->create(['ip_address' => '203.0.113.78', 'login_at' => now()->subDays(5)]);

        $this->artisan('auth-logger:anonymize', ['--days' => 30])
            ->expectsOutputToContain('Anonymized 1 log(s)')
            ->assertSuccessful();

        expect($old->refresh())
            ->ip_address->toBe('203.0.0.0')
            ->location->toBe(['country' => 'Netherlands', 'iso_code' => 'NL'])
            ->device_fingerprint->toBeNull()
            ->anonymized_at->not->toBeNull()
            ->and($recent->fresh()->ip_address)->toBe('203.0.113.78')
            ->and(AuthLogger::anonymizeOldLogs(30))->toBe(0);
    });

    it('needs a retention period to anonymize', function () {
        $this->artisan('auth-logger:anonymize')->assertFailed();

        config()->set('auth-logger.privacy.anonymize_after_days', '30');
        $this->artisan('auth-logger:anonymize')->assertSuccessful();
    });
});

describe('encryption (AUTH-16)', function () {
    it('encrypts ip addresses at rest and still recognises devices', function () {
        Notification::fake();
        config()->set('auth-logger.encryption.encrypt_ip', true);
        config()->set('auth-logger.notifications.new-device.enabled', true);
        $user = $this->createUser(['created_at' => now()->subDay()]);
        $this->withRequest('192.0.2.44');

        event(new Login('web', $user, false));
        event(new Login('web', $user, false));

        expect(DB::table('auth_logger')->pluck('ip_address')->all())->not->toContain('192.0.2.44')
            ->and($user->authentications()->first()->ip_address)->toBe('192.0.2.44')
            ->and(AuthLogger::findByIp('192.0.2.44'))->toHaveCount(2)
            ->and(AuthLogger::findByIp('192.0.2.45'))->toHaveCount(0);
        Notification::assertSentToTimes($user, NewDevice::class, 1);
    });

    it('keeps plaintext ip addresses readable after enabling encryption', function () {
        $user = $this->createUser();
        $log = AuthLogger::factory()->for($user, 'authenticatable')->create(['ip_address' => '192.0.2.50']);

        config()->set('auth-logger.encryption.encrypt_ip', true);

        expect($log->fresh()->ip_address)->toBe('192.0.2.50')
            ->and(AuthLogger::findByIp('192.0.2.50'))->toHaveCount(1);
    });
});
