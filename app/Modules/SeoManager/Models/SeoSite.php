<?php

namespace App\Modules\SeoManager\Models;

use App\Models\BaseModel;
use App\Modules\OutreachEngine\Support\Businesses;

/**
 * A website of one of our businesses (config/outreach.php 'businesses'). One business can
 * have many sites. Search Console and GA4 are read through the service account saved in
 * SEO Manager > Settings; gscProperty / ga4PropertyId say which property.
 */
class SeoSite extends BaseModel
{
    protected $table = 'seo_sites';

    protected $fillable = [
        'usersId', 'businessKey', 'name', 'url', 'host', 'sitemapUrl', 'gscProperty', 'ga4PropertyId',
        'gscStatus', 'gscError', 'gscCheckedAt', 'gaStatus', 'gaError', 'gaCheckedAt',
        'score', 'lastRunId', 'lastAnalyzedAt', 'notes', 'sitemapDueAt', 'sitemapTries', 'sitemapSentAt', 'sitemapError', 'growthOn', 'gaLeaveOut', 'delete_status',
    ];

    protected $casts = [
        'gscCheckedAt' => 'datetime',
        'gaCheckedAt' => 'datetime',
        'lastAnalyzedAt' => 'datetime',
        'score' => 'integer',
        'sitemapDueAt' => 'datetime',
        'sitemapSentAt' => 'datetime',
        'sitemapTries' => 'integer',
        'growthOn' => 'boolean',
        'gaLeaveOut' => 'array',
        'created_at' => 'datetime:Y-m-d H:i:s',
        'updated_at' => 'datetime:Y-m-d H:i:s',
    ];

    public function scopeActive($query)
    {
        return $query->where('delete_status', 'active');
    }

    public function scopeForUser($query, $userId)
    {
        return $query->where('usersId', $userId);
    }

    public function business(): ?array
    {
        return Businesses::get($this->businessKey);
    }

    /** "https://www.TouristGuide.ph/x" -> "touristguide.ph" */
    public static function hostOf(?string $url): string
    {
        $url = trim((string) $url);
        if ($url === '') {
            return '';
        }
        $host = parse_url(preg_match('#^[a-z][a-z0-9+.-]*://#i', $url) ? $url : 'https://' . $url, PHP_URL_HOST);

        return strtolower(preg_replace('/^www\./i', '', (string) $host));
    }

    /** The address with a scheme and no trailing slash: "touristguide.ph" -> "https://touristguide.ph". */
    public static function normalUrl(string $url): string
    {
        $url = trim($url);
        if (!preg_match('#^https?://#i', $url)) {
            $url = 'https://' . ltrim($url, '/');
        }
        $p = parse_url($url);
        $out = strtolower($p['scheme'] ?? 'https') . '://' . strtolower((string) ($p['host'] ?? ''));
        if (!empty($p['port'])) {
            $out .= ':' . $p['port'];
        }
        $path = rtrim((string) ($p['path'] ?? ''), '/');

        return $out . $path;
    }

    public function sitemap(): string
    {
        return $this->sitemapUrl ?: rtrim($this->url, '/') . '/sitemap.xml';
    }

    /** Does this address belong to the site (same host, www or not)? */
    public function owns(string $url): bool
    {
        return self::hostOf($url) === $this->host;
    }

    public function toBrief(): array
    {
        $b = $this->business();

        return [
            'id' => $this->id,
            'name' => $this->name,
            'url' => $this->url,
            'host' => $this->host,
            'businessKey' => $this->businessKey,
            'business' => $b['name'] ?? $this->businessKey,
            'color' => $b['color'] ?? '#556ee6',
            'icon' => $b['icon'] ?? null,
            'sitemapUrl' => $this->sitemapUrl,
            'gscProperty' => $this->gscProperty,
            'ga4PropertyId' => $this->ga4PropertyId,
            'gscStatus' => $this->gscStatus,
            'gscError' => $this->gscError,
            'gaStatus' => $this->gaStatus,
            'gaError' => $this->gaError,
            'score' => $this->score,
            'lastAnalyzedAt' => $this->lastAnalyzedAt ? $this->lastAnalyzedAt->timezone('Asia/Manila')->format('Y-m-d H:i') : null,
            'notes' => $this->notes,
        ];
    }
}
