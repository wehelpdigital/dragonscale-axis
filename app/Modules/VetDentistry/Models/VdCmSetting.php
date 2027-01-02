<?php

namespace App\Modules\VetDentistry\Models;

use App\Models\BaseModel;
use Illuminate\Support\Facades\Crypt;

/**
 * Veterinary Dentistry > ClassMarker's settings, one row per key, shared by everyone who may open the
 * module. Secrets (the ClassMarker API key and secret, the Google service account) are encrypted with
 * APP_KEY; one this server cannot read comes back as null. Never shown, logged or sent anywhere but to
 * ClassMarker / Google.
 *
 *   api.key, api.secret (secret)      ClassMarker's API key and secret
 *   api.signature                     sha256 (ClassMarker's current one) or md5 (the old tool's), the one that worked
 *   api.calls, api.waitUntil          our count of calls in the last hour (ClassMarker allows 30), its "wait until"
 *   report.passMark, report.timezone  70, America/New_York
 *   fetch.*                           what has been fetched (ClassmarkerFetch)
 *   google.sa (secret), google.email  the Google service account JSON and its client_email
 */
class VdCmSetting extends BaseModel
{
    protected $table = 'vd_cm_settings';

    protected $fillable = ['settingKey', 'settingValue', 'isSecret', 'updatedBy'];

    protected $hidden = ['settingValue'];

    protected $casts = ['isSecret' => 'boolean'];

    public static function get(string $key, ?string $default = null): ?string
    {
        $row = static::query()->where('settingKey', $key)->first(['settingValue', 'isSecret']);
        if (! $row) {
            return $default;
        }
        $raw = $row->getRawOriginal('settingValue');
        if ($row->isSecret && $raw !== null && $raw !== '') {
            try {
                $raw = Crypt::decryptString($raw);
            } catch (\Throwable $e) {
                $raw = null;
            }
        }

        return ($raw === null || $raw === '') ? $default : (string) $raw;
    }

    public static function int(string $key, ?int $default = null): ?int
    {
        $value = self::get($key);

        return ($value === null || ! is_numeric($value)) ? $default : (int) $value;
    }

    public static function put(string $key, $value, bool $secret = false, ?int $by = null): void
    {
        $value = ($value === null || $value === '') ? null : (string) $value;
        static::updateOrCreate(
            ['settingKey' => $key],
            ['settingValue' => ($secret && $value !== null) ? Crypt::encryptString($value) : $value, 'isSecret' => $secret, 'updatedBy' => $by]
        );
    }

    /** Several at once: [key => value] (none of them secret). */
    public static function putMany(array $values, ?int $by = null): void
    {
        foreach ($values as $key => $value) {
            self::put($key, $value, false, $by);
        }
    }

    public static function has(string $key): bool
    {
        return self::get($key) !== null;
    }

    /** "ab12••••••••9f2c" for the screen; never the value itself. */
    public static function masked(string $key): ?string
    {
        $value = self::get($key);
        if ($value === null) {
            return null;
        }
        $n = mb_strlen($value);

        return $n <= 8 ? str_repeat('•', $n) : mb_substr($value, 0, 4) . str_repeat('•', 8) . mb_substr($value, -4);
    }
}
