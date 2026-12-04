<?php

namespace Siberfx\AuthenticationLogger\Casts;

use Illuminate\Contracts\Database\Eloquent\CastsAttributes;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Crypt;

/**
 * Encrypts the IP address at rest when `encryption.encrypt_ip` is enabled.
 *
 * Reading is tolerant: plaintext values (written before encryption was enabled,
 * or while it is disabled) are returned as they are.
 *
 * @implements CastsAttributes<string|null, string|null>
 */
class EncryptedIp implements CastsAttributes
{
    public function get(Model $model, string $key, mixed $value, array $attributes): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }

        $value = (string) $value;

        if (filter_var($value, FILTER_VALIDATE_IP) !== false) {
            return $value;
        }

        try {
            return Crypt::decryptString($value);
        } catch (DecryptException) {
            return $value;
        }
    }

    public function set(Model $model, string $key, mixed $value, array $attributes): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }

        return config('auth-logger.encryption.encrypt_ip')
            ? Crypt::encryptString((string) $value)
            : (string) $value;
    }
}
