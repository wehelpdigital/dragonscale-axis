<?php

namespace App\Models;

use Illuminate\Support\Facades\Crypt;

/**
 * Studio's settings, one row per key (studio_settings), shared by every admin:
 * the platforms' developer-app credentials (`app.{meta|google|tiktok|linkedin|x}.id`
 * and `.secret`) and the AI keys (`ai.openai.key`, `ai.gemini.key`,
 * `ai.claude.key`, `ai.text.provider`, model choices). Secret values are
 * encrypted with APP_KEY; one this server cannot read comes back as null.
 */
class StudioSetting extends BaseModel
{
    protected $table = 'studio_settings';

    protected $fillable = ['settingKey', 'settingValue', 'isSecret', 'usersId'];

    protected $hidden = ['settingValue'];

    protected $casts = ['isSecret' => 'boolean'];

    /** @var array<string, string|null>|null */
    private static ?array $memo = null;

    public static function get(string $key, $default = null): ?string
    {
        $value = self::loadAll()[$key] ?? null;

        return ($value === null || $value === '') ? $default : $value;
    }

    public static function put(string $key, $value, bool $secret = false, ?int $userId = null): void
    {
        $value = ($value === null || $value === '') ? null : (string) $value;
        static::updateOrCreate(
            ['settingKey' => $key],
            ['settingValue' => ($secret && $value !== null) ? Crypt::encryptString($value) : $value, 'isSecret' => $secret, 'usersId' => $userId]
        );
        self::$memo = null;
    }

    public static function has(string $key): bool
    {
        return self::get($key) !== null;
    }

    /** "sk-a••••••••9f2c" for the screen; never the key itself. */
    public static function masked(string $key): ?string
    {
        $value = self::get($key);
        if ($value === null) {
            return null;
        }
        $n = mb_strlen($value);

        return $n <= 8 ? str_repeat('•', $n) : mb_substr($value, 0, 4) . str_repeat('•', 8) . mb_substr($value, -4);
    }

    public static function forget(): void
    {
        self::$memo = null;
    }

    /** @return array<string, string|null> */
    private static function loadAll(): array
    {
        if (self::$memo !== null) {
            return self::$memo;
        }
        $out = [];
        foreach (static::query()->get(['settingKey', 'settingValue', 'isSecret']) as $row) {
            $raw = $row->getRawOriginal('settingValue');
            if ($row->isSecret && $raw !== null && $raw !== '') {
                try {
                    $raw = Crypt::decryptString($raw);
                } catch (\Throwable $e) {
                    $raw = null;
                }
            }
            $out[$row->settingKey] = $raw;
        }

        return self::$memo = $out;
    }
}
