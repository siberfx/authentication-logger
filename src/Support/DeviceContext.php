<?php

namespace Siberfx\AuthenticationLogger\Support;

use Illuminate\Http\Request;
use Siberfx\AuthenticationLogger\AuthenticationLogger;

/**
 * Everything the listeners need to know about the device behind the current request.
 */
final readonly class DeviceContext
{
    public function __construct(
        /** The IP address as stored: trusted, and anonymized when enabled. */
        public ?string $ip,
        /** The full trusted IP address, used for the geo lookup only and never stored when anonymizing. */
        public ?string $rawIp,
        /** The sanitized user agent. */
        public ?string $userAgent,
        /** Keyed hash of the configured fingerprint fields. */
        public string $fingerprint,
        public ?string $correlationId = null,
    ) {}

    public static function fromRequest(?Request $request): self
    {
        $rawIp = AuthenticationLogger::resolveTrustedIp($request);
        $ip = AuthenticationLogger::anonymizeIp($rawIp);
        $userAgent = AuthenticationLogger::sanitizeUserAgent($request?->userAgent());

        return new self(
            ip: $ip,
            rawIp: $rawIp,
            userAgent: $userAgent,
            fingerprint: self::fingerprint($request, $ip, $userAgent),
            correlationId: AuthenticationLogger::correlationId($request),
        );
    }

    /**
     * Hash the configured fingerprint fields with the application key.
     */
    public static function fingerprint(?Request $request, ?string $ip, ?string $userAgent): string
    {
        $fields = (array) config('auth-logger.device.fingerprint_fields', ['ip', 'user_agent']);
        $parts = [];

        foreach ($fields as $field) {
            $field = (string) $field;

            $value = match (true) {
                $field === 'ip' => $ip,
                $field === 'user_agent' => $userAgent,
                $field === 'accept_language' => $request?->header('Accept-Language'),
                str_starts_with($field, 'header:') => $request?->header(substr($field, 7)),
                str_starts_with($field, 'input:') => $request?->input(substr($field, 6)),
                default => null,
            };

            $parts[] = $field.'='.(is_scalar($value) ? mb_substr((string) $value, 0, 255) : '');
        }

        $payload = implode("\0", $parts);
        $key = config('app.key');

        return is_string($key) && $key !== ''
            ? hash_hmac('sha256', $payload, $key)
            : hash('sha256', $payload);
    }

    /**
     * Base context for structured log entries.
     *
     * @return array<string, mixed>
     */
    public function logContext(): array
    {
        return array_filter([
            'ip_address' => $this->ip,
            'user_agent' => $this->userAgent,
            'device_fingerprint' => $this->fingerprint,
            'correlation_id' => $this->correlationId,
        ], fn ($value) => $value !== null);
    }
}
