<?php

namespace App\Modules\Crm\Services;

use App\Modules\Crm\Models\CrmField;
use App\Modules\Crm\Models\CrmSetting;
use App\Modules\Crm\Models\CrmTag;
use App\Modules\OutreachEngine\Support\Businesses;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Schema;

/**
 * The CRM's shared bits: is it installed, our companies (config/outreach.php businesses), the
 * settings (what Lead Finder brings in by itself), the custom fields and the "Lead" tag.
 */
class Crm
{
    public const DEFAULTS = [
        // Lead Finder: who comes into the CRM by itself
        'collect' => true,
        'collectReplied' => true,
        'collectOpened' => true,
        // emailed by a flow and no bounce after this many days ("with or without results")
        'collectDelivered' => true,
        'deliveredDays' => 3,
        // passed the email check (Reoon: it exists) but never emailed
        'collectChecked' => false,
        // the ones who asked to stop come in too (marked "Do not email"), so nobody emails them by mistake
        'collectStopped' => true,
        // every contact Lead Finder brings in gets the tag "Lead"
        'tagLead' => true,
        // the company of an email sent from the main mailbox with no company ('' = none)
        'noCompanyBusiness' => 'johntugare',
    ];

    public static function installed(): bool
    {
        static $yes = null;
        if ($yes === true) {
            return true;
        }
        try {
            return $yes = Schema::hasTable('crm_contacts') && Schema::hasTable('crm_settings');
        } catch (\Throwable $e) {
            return false;
        }
    }

    /** Tests make the tables after the first question. */
    public static function forget(): void
    {
        Cache::forget('crm:settings');
    }

    // ==================== companies ====================

    /** Our companies: key => [name, color, website, icon]. */
    public static function companies(): array
    {
        $out = [];
        foreach (Businesses::all() as $key => $b) {
            $out[$key] = [
                'key' => $key,
                'name' => (string) ($b['name'] ?? $key),
                'color' => (string) ($b['color'] ?? '#556ee6'),
                'website' => (string) ($b['website'] ?? ''),
                'icon' => $b['icon'] ?? null,
            ];
        }

        return $out;
    }

    public static function company(?string $key): ?array
    {
        return self::companies()[(string) $key] ?? null;
    }

    public static function companyName(?string $key): string
    {
        return self::company($key)['name'] ?? (string) $key;
    }

    // ==================== settings ====================

    public static function settings(): array
    {
        $saved = [];
        if (self::installed()) {
            $row = CrmSetting::where('settingKey', 'collect')->first();
            $saved = (array) ($row->value ?? []);
        }
        $v = array_merge(self::DEFAULTS, array_intersect_key($saved, self::DEFAULTS));
        foreach (['collect', 'collectReplied', 'collectOpened', 'collectDelivered', 'collectChecked', 'collectStopped', 'tagLead'] as $flag) {
            $v[$flag] = (bool) $v[$flag];
        }
        $v['deliveredDays'] = max(1, min(30, (int) $v['deliveredDays']));
        $v['noCompanyBusiness'] = self::company($v['noCompanyBusiness']) ? (string) $v['noCompanyBusiness'] : '';

        return $v;
    }

    public static function saveSettings(array $values): array
    {
        $now = array_merge(self::settings(), array_intersect_key($values, self::DEFAULTS));
        CrmSetting::updateOrCreate(['settingKey' => 'collect'], ['value' => $now]);

        return self::settings();
    }

    /** A value the CRM keeps for itself (the collector's place, its last run). */
    public static function state(string $key, $default = null)
    {
        $row = CrmSetting::where('settingKey', 'state.' . $key)->first();

        return $row ? ($row->value['v'] ?? $default) : $default;
    }

    public static function putState(string $key, $value): void
    {
        CrmSetting::updateOrCreate(['settingKey' => 'state.' . $key], ['value' => ['v' => $value]]);
    }

    // ==================== fields and tags ====================

    /** The custom fields, in order. */
    public static function fields()
    {
        return CrmField::active()->orderBy('fieldOrder')->orderBy('id')->get();
    }

    /** The tag "Lead" the CRM gives to the people Lead Finder brings in (made the first time). */
    public static function leadTag(): CrmTag
    {
        $tag = CrmTag::where('tagKey', CrmTag::LEAD)->first();
        if (! $tag) {
            $tag = CrmTag::create(['name' => 'Lead', 'color' => '#f1b44c', 'tagKey' => CrmTag::LEAD, 'tagOrder' => 0, 'delete_status' => 'active']);
        } elseif ($tag->delete_status !== 'active') {
            $tag->update(['delete_status' => 'active']);
        }

        return $tag;
    }

    /**
     * The {tokens} an email to a contact may use: [token, label]. The custom fields are theirs
     * by key ({company_size}).
     */
    public static function tokens(): array
    {
        $out = [
            ['token' => '{first_name}', 'label' => 'First name'],
            ['token' => '{last_name}', 'label' => 'Last name'],
            ['token' => '{name}', 'label' => 'Full name'],
            ['token' => '{email}', 'label' => 'Email'],
            ['token' => '{business_name}', 'label' => 'Their business'],
            ['token' => '{job_title}', 'label' => 'Job title'],
            ['token' => '{phone}', 'label' => 'Phone'],
            ['token' => '{website}', 'label' => 'Their website'],
            ['token' => '{town}', 'label' => 'Town'],
            ['token' => '{province}', 'label' => 'Province'],
            ['token' => '{country}', 'label' => 'Country'],
            ['token' => '{category}', 'label' => 'Kind of business'],
        ];
        if (self::installed()) {
            foreach (self::fields() as $f) {
                $out[] = ['token' => '{' . $f->fieldKey . '}', 'label' => $f->label];
            }
        }

        return $out;
    }
}
