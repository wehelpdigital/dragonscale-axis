<?php

namespace App\Modules\VetDentistry\Models;

use App\Models\BaseModel;
use Illuminate\Support\Str;

/**
 * A WordPress site with a DS AXIS plugin (resources/wordpress/CONTRACT.md): the main website
 * (role main, the SEO Connector) or the course site (role course, the Course Connector).
 * Shared by everyone who may open Veterinary Dentistry.
 */
class VdWpSite extends BaseModel
{
    protected $table = 'vd_wp_sites';

    protected $fillable = ['role', 'name', 'url', 'siteKey', 'secret', 'status', 'lastSeenAt', 'lastError', 'info', 'seoSiteId', 'createdBy', 'delete_status'];

    protected $casts = [
        'secret' => 'encrypted',
        'info' => 'array',
        'lastSeenAt' => 'datetime',
        'created_at' => 'datetime:Y-m-d H:i:s',
        'updated_at' => 'datetime:Y-m-d H:i:s',
    ];

    protected $hidden = ['secret'];

    public const ROLES = ['main' => 'Main website (SEO)', 'course' => 'Course site (LearnDash)'];

    public function scopeActive($query)
    {
        return $query->where('delete_status', 'active');
    }

    public function scopeRole($query, string $role)
    {
        return $query->where('role', $role);
    }

    /** The connected site of a role (the newest), or null. */
    public static function connected(string $role): ?self
    {
        return self::active()->role($role)->where('status', 'connected')->orderByDesc('id')->first();
    }

    /** A new site with its key and secret. */
    public static function make(string $role, string $name, string $url, ?int $by = null): self
    {
        return self::create([
            'role' => $role, 'name' => $name, 'url' => self::cleanUrl($url),
            'siteKey' => 'ws_' . Str::lower(Str::random(24)), 'secret' => Str::random(48),
            'status' => 'new', 'createdBy' => $by, 'delete_status' => 'active',
        ]);
    }

    /** "https://example.com/" -> "https://example.com" (the address the plugin's REST API is under). */
    public static function cleanUrl(string $url): string
    {
        $url = trim($url);
        if ($url !== '' && ! preg_match('#^https?://#i', $url)) {
            $url = 'https://' . $url;
        }

        return rtrim($url, '/');
    }

    /** What the admin pastes into the plugin (CONTRACT.md section 1). */
    public function connectionCode(?string $axisUrl = null): string
    {
        $json = json_encode(['v' => 1, 'axis' => rtrim($axisUrl ?: (string) config('app.url'), '/'), 'site' => $this->siteKey,
            'secret' => $this->secret, 'role' => $this->role], JSON_UNESCAPED_SLASHES);

        return rtrim(strtr(base64_encode($json), '+/', '-_'), '=');
    }

    /** A new secret (the old code stops working). */
    public function rotateSecret(): void
    {
        $this->forceFill(['secret' => Str::random(48), 'status' => 'new'])->save();
    }

    public function plugin(): string
    {
        return $this->role === 'course' ? 'course' : 'seo';
    }
}
