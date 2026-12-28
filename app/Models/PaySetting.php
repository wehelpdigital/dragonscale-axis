<?php

namespace App\Models;

/**
 * Settings > Payments' shelf (pay_settings), one row per key. Never secrets.
 *
 *   main   the AI receipt check (on, approve by itself, review hours, more for the
 *          AI to know), PayPal on/off and its Sandbox test, and which other
 *          businesses' checkouts get the main accounts copied to them
 */
class PaySetting extends BaseModel
{
    protected $table = 'pay_settings';

    protected $fillable = ['settingKey', 'settingValue', 'updatedBy'];

    protected $casts = [
        'updatedBy' => 'integer',
        'created_at' => 'datetime:Y-m-d H:i:s',
        'updated_at' => 'datetime:Y-m-d H:i:s',
    ];

    public static function getJson(string $key, array $default = []): array
    {
        $decoded = json_decode((string) static::where('settingKey', $key)->value('settingValue'), true);

        return is_array($decoded) ? $decoded : $default;
    }

    public static function setJson(string $key, array $value, ?int $by = null): void
    {
        static::updateOrCreate(
            ['settingKey' => $key],
            ['settingValue' => json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), 'updatedBy' => $by]
        );
    }
}
