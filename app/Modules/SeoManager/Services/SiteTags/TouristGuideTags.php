<?php

namespace App\Modules\SeoManager\Services\SiteTags;

use App\Http\Controllers\resortGuruAdmin\RgSettingsController;
use App\Support\RgDb;
use Illuminate\Support\Collection;

/**
 * TouristGuide.ph's tags: the rg_settings rows of the groups "analytics" and "verification" (the site's
 * App\Support\SiteTags prints them), the same rows Resort Guru > Settings edits. Their labels and help come from the
 * rows, so both screens say the same; saving cleans each value the way that screen does
 * (RgSettingsController::cleanSiteTag). The live site keeps its settings for 5 minutes (RgSetting::get).
 */
final class TouristGuideTags extends SiteTagStore
{
    public const GROUPS = ['analytics' => ['Analytics', 'bx-line-chart'], 'verification' => ['Search verification', 'bx-badge-check']];

    /** setting => meta name, as the site's SiteTags::VERIFY */
    public const VERIFY = [
        'verify_google' => 'google-site-verification',
        'verify_bing' => 'msvalidate.01',
        'verify_yandex' => 'yandex-verification',
        'verify_pinterest' => 'p:domain_verify',
        'verify_facebook' => 'facebook-domain-verification',
    ];

    private ?Collection $rows = null;

    private function rows(): Collection
    {
        return $this->rows ??= RgDb::table('rg_settings')->whereIn('group', array_keys(self::GROUPS))
            ->orderByRaw("FIELD(`group`, 'analytics', 'verification')")->orderBy('sort_order')->orderBy('key')->get()->keyBy('key');
    }

    public function unavailable(): ?string
    {
        try {
            if (!RgDb::schema()->hasTable('rg_settings') || $this->rows()->isEmpty()) {
                return 'TouristGuide.ph has no analytics or verification settings yet (its 2026_12_10 migration adds them).';
            }
        } catch (\Throwable $e) {
            return 'TouristGuide.ph\'s database did not answer: ' . $e->getMessage();
        }

        return null;
    }

    public function groups(): array
    {
        $out = [];
        foreach (self::GROUPS as $g => [$title, $icon]) {
            $fields = $this->rows()->where('group', $g)->map(fn ($r) => self::field(
                $r->key,
                (string) ($r->label ?: $r->key),
                $r->type === 'bool' ? 'switch' : ($r->type === 'text' ? 'code' : 'text'),
                (string) ($r->help_text ?? ''),
                $r->type === 'bool' ? (bool) $r->value : (string) $r->value,
            ))->values()->all();
            if ($fields) {
                $out[] = ['key' => $g, 'title' => $title, 'icon' => $icon, 'fields' => $fields];
            }
        }

        return $out;
    }

    public function about(): array
    {
        return [
            ['kind' => 'ok', 'text' => 'Kept in TouristGuide.ph\'s own settings, the same ones Resort Guru > Settings shows. The live site picks up a change within 5 minutes.'],
        ];
    }

    public function save(array $in): array
    {
        $notes = [];
        $write = [];
        foreach ($this->rows() as $key => $r) {
            if (!array_key_exists($key, $in)) {
                continue;
            }
            if ($r->type === 'bool') {
                $write[$key] = filter_var($in[$key], FILTER_VALIDATE_BOOLEAN) ? '1' : '0';
                continue;
            }
            $value = is_scalar($in[$key]) ? trim((string) $in[$key]) : '';
            if (mb_strlen($value) > 20000) {
                throw new SiteTagError(($r->label ?: $key) . ' is too long. Nothing was saved.');
            }
            [$value, $note] = RgSettingsController::cleanSiteTag($key, $value);
            if ($note) {
                $notes[] = $note;
            }
            $write[$key] = $value;
        }
        RgDb::transaction(function () use ($write) {
            foreach ($write as $key => $value) {
                RgDb::table('rg_settings')->where('key', $key)->update(['value' => $value, 'updated_at' => now()]);
            }
        });
        $this->rows = null;

        return $notes;
    }

    public function expected(): array
    {
        $v = fn ($k) => trim((string) ($this->rows()->get($k)->value ?? ''));
        $out = [];
        $on = $this->rows()->has('analytics_enabled') ? (bool) $v('analytics_enabled') : true;
        if ($on) {
            preg_match_all('~\b(?:G|AW|DC)-[A-Z0-9]{4,20}\b~', strtoupper($v('analytics_ga4_id')), $m);
            foreach (array_unique($m[0]) as $id) {
                $out[] = ['Google tag ' . $id, 'text', $id];
            }
            if (preg_match('~\bGTM-[A-Z0-9]{4,12}\b~', strtoupper($v('analytics_gtm_id')), $m)) {
                $out[] = ['Tag Manager ' . $m[0], 'text', $m[0]];
            }
            if (preg_match('~^[a-z0-9]{6,20}$~i', $v('analytics_clarity_id'))) {
                $out[] = ['Clarity ' . strtolower($v('analytics_clarity_id')), 'text', strtolower($v('analytics_clarity_id'))];
            }
            if (preg_match('~^\d{6,20}$~', $v('analytics_meta_pixel_id'))) {
                $out[] = ['Meta Pixel ' . $v('analytics_meta_pixel_id'), 'text', $v('analytics_meta_pixel_id')];
            }
        }
        foreach (self::VERIFY as $key => $name) {
            foreach (self::codes($v($key)) as $code) {
                if (self::isCode($code)) {
                    $out[] = [((string) ($this->rows()->get($key)->label ?? $key)) . ' code', 'meta', $name, $code];
                }
            }
        }

        return $out;
    }
}
