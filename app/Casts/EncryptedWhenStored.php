<?php

namespace App\Casts;

use Illuminate\Contracts\Database\Eloquent\CastsAttributes;
use Illuminate\Contracts\Database\Eloquent\ComparesCastableAttributes;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Crypt;

/**
 * Encrypts a text column in the database (with APP_KEY) and still reads a value stored before
 * the column was encrypted.
 *
 * Every write is encrypted. A row written earlier holds plain text until it is next saved or until
 * `php artisan security:encrypt-stored-values` is run, and reads as it always did in the meantime,
 * so no release step has to happen in a particular order.
 *
 * APP_KEY must never be replaced without listing the old key in APP_PREVIOUS_KEYS: a value
 * encrypted with a key the application no longer has cannot be read.
 *
 * @implements CastsAttributes<string|null, string|null>
 */
class EncryptedWhenStored implements CastsAttributes, ComparesCastableAttributes
{
    public function get(Model $model, string $key, mixed $value, array $attributes): ?string
    {
        return self::reveal($value);
    }

    public function set(Model $model, string $key, mixed $value, array $attributes): ?string
    {
        return $value === null || $value === '' ? $value : Crypt::encryptString((string) $value);
    }

    /** Two stored values are the same when they decrypt to the same text: encrypting twice never gives the same result. */
    public function compare(Model $model, string $key, mixed $firstValue, mixed $secondValue): bool
    {
        return self::reveal($firstValue) === self::reveal($secondValue);
    }

    public static function reveal(mixed $stored): ?string
    {
        if ($stored === null || $stored === '') {
            return $stored;
        }

        return self::isEncrypted((string) $stored) ? Crypt::decryptString((string) $stored) : (string) $stored;
    }

    /** True for a value this application encrypted; false for text stored before encryption was added. */
    public static function isEncrypted(string $stored): bool
    {
        $payload = json_decode((string) base64_decode($stored, true), true);

        if (! is_array($payload) || ! isset($payload['iv'], $payload['value'], $payload['mac'])) {
            return false;
        }

        try {
            Crypt::decryptString($stored);

            return true;
        } catch (DecryptException) {
            // The shape of an encrypted value, but not readable with this key: surface it, never
            // hand the cipher text on as if it were the card token or tax id.
            throw new DecryptException('A stored value could not be decrypted. Was APP_KEY changed without APP_PREVIOUS_KEYS?');
        }
    }
}
