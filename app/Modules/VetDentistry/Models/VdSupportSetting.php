<?php

namespace App\Modules\VetDentistry\Models;

use App\Models\BaseModel;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;

/**
 * Email support's settings, one row a key (vd_support_settings). Secrets (the mailbox passwords,
 * the Keap key) are kept encrypted with the app key and never sent to a page: get() decrypts them
 * for the server only.
 */
class VdSupportSetting extends BaseModel
{
    protected $table = 'vd_support_settings';

    protected $fillable = ['settingKey', 'settingValue', 'isSecret', 'updatedBy'];

    protected $casts = [
        'isSecret' => 'boolean',
        'created_at' => 'datetime:Y-m-d H:i:s',
        'updated_at' => 'datetime:Y-m-d H:i:s',
    ];

    protected $hidden = ['settingValue'];

    private const CACHE = 'vd.support.settings';

    /** @return array<string, array{value: ?string, secret: bool}> */
    private static function all_(): array
    {
        return Cache::remember(self::CACHE, 60, function () {
            $out = [];
            foreach (self::query()->get(['settingKey', 'settingValue', 'isSecret']) as $row) {
                $out[$row->settingKey] = ['value' => $row->settingValue, 'secret' => (bool) $row->isSecret];
            }

            return $out;
        });
    }

    public static function get(string $key, $default = null)
    {
        $row = self::all_()[$key] ?? null;
        if (! $row || $row['value'] === null || $row['value'] === '') {
            return $default;
        }
        if ($row['secret']) {
            try {
                return Crypt::decryptString($row['value']);
            } catch (\Throwable $e) {
                return $default;
            }
        }

        return $row['value'];
    }

    public static function bool(string $key, bool $default = false): bool
    {
        $v = self::get($key);

        return $v === null ? $default : in_array((string) $v, ['1', 'true', 'on', 'yes'], true);
    }

    public static function int(string $key, int $default = 0): int
    {
        $v = self::get($key);

        return $v === null || ! is_numeric($v) ? $default : (int) $v;
    }

    /** Whether a secret is saved (for "saved" on the page, never the value). */
    public static function has(string $key): bool
    {
        return self::get($key) !== null;
    }

    public static function put(string $key, $value, bool $secret = false, ?int $by = null): void
    {
        $value = $value === null ? null : (is_bool($value) ? ($value ? '1' : '0') : (string) $value);
        if ($secret && $value !== null && $value !== '') {
            $value = Crypt::encryptString($value);
        }
        self::query()->updateOrCreate(['settingKey' => $key], ['settingValue' => $value, 'isSecret' => $secret, 'updatedBy' => $by]);
        Cache::forget(self::CACHE);
    }

    public static function forget(string $key): void
    {
        self::query()->where('settingKey', $key)->delete();
        Cache::forget(self::CACHE);
    }

    /** "KeapAK-1234…wxyz" style: enough to recognise a key, never the key. */
    public static function masked(string $key): ?string
    {
        $v = (string) self::get($key, '');
        if ($v === '') {
            return null;
        }
        $len = mb_strlen($v);

        return $len <= 8 ? str_repeat('•', $len) : mb_substr($v, 0, 4) . str_repeat('•', 6) . mb_substr($v, -4);
    }
}
