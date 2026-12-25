<?php

namespace App\Models;

/**
 * The Meetly module's settings shelf (meetly_settings), one row per key.
 * Never secrets: those live only in the environment.
 *
 *   plans     overrides of the plan table (prices, limits, active) per plan key
 *   hourPack  webinar time (enabled, hours per pack, price, validDays)
 *   storage   the price of each extra storage pack, by its key
 *   pay       GCash account and note, AI receipt check, PayPal on/off, support email
 *   reminders the e-mails before a plan ends (MeetlyPlanReminders): on/off, days, sender, subjects and texts
 *   ai        AI clips in the video editor: on/off, Claude model and budget per credit cycle, renew day, Gemini model
 *   aiUsage   what Meetly last reported of its AI spending (no keys: only whether they are set)
 */
class MeetlySetting extends BaseModel
{
    protected $table = 'meetly_settings';

    protected $fillable = ['settingKey', 'settingValue', 'updatedBy'];

    protected $casts = [
        'updatedBy' => 'integer',
        'created_at' => 'datetime:Y-m-d H:i:s',
        'updated_at' => 'datetime:Y-m-d H:i:s',
    ];

    public static function getValue(string $key, $default = null)
    {
        return static::where('settingKey', $key)->value('settingValue') ?? $default;
    }

    public static function setValue(string $key, $value, ?int $by = null): void
    {
        static::updateOrCreate(
            ['settingKey' => $key],
            ['settingValue' => $value === null ? null : (string) $value, 'updatedBy' => $by]
        );
    }

    public static function getJson(string $key, array $default = []): array
    {
        $decoded = json_decode((string) static::getValue($key, ''), true);

        return is_array($decoded) ? $decoded : $default;
    }

    public static function setJson(string $key, array $value, ?int $by = null): void
    {
        static::setValue($key, json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), $by);
    }
}
