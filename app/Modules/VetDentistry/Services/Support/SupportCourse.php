<?php

namespace App\Modules\VetDentistry\Services\Support;

use App\Modules\VetDentistry\Models\VdWpSite;
use App\Modules\VetDentistry\Services\WordPress\WpClient;
use App\Modules\VetDentistry\Services\WordPress\WpError;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Route;

/**
 * The course site (LearnDash + Keap) through the DS AXIS Course Connector plugin
 * (resources/wordpress/CONTRACT.md: user_lookup, courses, password_link, enroll, unenroll, sync_tags).
 * Which site: Settings' choice (course.siteId) when it is still connected, else the newest connected
 * course site. Reads are cached a minute (the courses list ten), a change forgets them.
 */
final class SupportCourse
{
    public static function site(): ?VdWpSite
    {
        if (! \Illuminate\Support\Facades\Schema::hasTable('vd_wp_sites')) {
            return null;
        }
        $id = (int) SupportSettings::get('course.siteId', 0);
        if ($id > 0) {
            $site = VdWpSite::active()->role('course')->where('status', 'connected')->find($id);
            if ($site) {
                return $site;
            }
        }

        return VdWpSite::connected('course');
    }

    /** What the pages say when there is no course site, with the WordPress sites page's address (when that page exists). */
    public static function missing(): array
    {
        return ['message' => 'No course site is connected yet. Add it and install the DS AXIS Course Connector plugin on it.',
            'url' => Route::has('vd-wordpress.index') ? route('vd-wordpress.index') : null];
    }

    /** @throws WpError */
    private static function client(): WpClient
    {
        $site = self::site();
        if (! $site) {
            throw new WpError('no_site', self::missing()['message']);
        }

        return WpClient::for($site);
    }

    private static function key(string $what): string
    {
        return 'vd.course.' . (self::site()?->id ?? 0) . '.' . $what;
    }

    /** The account, its Keap tags and every course with access and progress (CONTRACT user_lookup). @throws WpError */
    public static function lookup(string $email, bool $fresh = false): array
    {
        $email = strtolower(trim($email));
        $key = self::key('u.' . md5($email));
        if (! $fresh && ($hit = Cache::get($key)) !== null) {
            return $hit;
        }
        $data = self::client()->call('user_lookup', ['email' => $email]);
        $data['courses'] = array_values(array_map([self::class, 'course'], (array) ($data['courses'] ?? [])));
        Cache::put($key, $data, 60);

        return $data;
    }

    /** @return array<int, array> every course (CONTRACT courses) @throws WpError */
    public static function courses(bool $fresh = false): array
    {
        $key = self::key('courses');
        if (! $fresh && ($hit = Cache::get($key)) !== null) {
            return $hit;
        }
        $items = array_values(array_map(fn ($c) => [
            'id' => (int) ($c['id'] ?? 0), 'title' => (string) ($c['title'] ?? ''), 'url' => (string) ($c['url'] ?? ''), 'status' => (string) ($c['status'] ?? ''),
            'price_type' => (string) ($c['price_type'] ?? ''), 'steps_total' => (int) ($c['steps_total'] ?? 0),
            'tags_needed' => array_values(array_map('strval', (array) ($c['tags_needed'] ?? []))),
            'tags_applied_on_enrol' => array_values(array_map('strval', (array) ($c['tags_applied_on_enrol'] ?? []))),
        ], (array) (self::client()->call('courses', [])['items'] ?? [])));
        Cache::put($key, $items, 600);

        return $items;
    }

    /** @return array{url: string, expires_hours: int} @throws WpError */
    public static function passwordLink(string $email): array
    {
        $data = self::client()->call('password_link', ['email' => strtolower(trim($email))]);
        $url = (string) ($data['url'] ?? '');
        if (! preg_match('#^https?://#i', $url)) {
            throw new WpError('bad_reply', 'The course site did not give a link.');
        }

        return ['url' => $url, 'expires_hours' => (int) ($data['expires_hours'] ?? 24)];
    }

    /** @throws WpError */
    public static function enroll(string $email, int $courseId, string $note): array
    {
        $out = self::client()->call('enroll', ['email' => strtolower(trim($email)), 'course_id' => $courseId, 'note' => mb_substr($note, 0, 300)]);
        self::forget($email);

        return $out;
    }

    /** @throws WpError */
    public static function unenroll(string $email, int $courseId, string $note): array
    {
        $out = self::client()->call('unenroll', ['email' => strtolower(trim($email)), 'course_id' => $courseId, 'note' => mb_substr($note, 0, 300)]);
        self::forget($email);

        return $out;
    }

    /** The course site reads the person's Keap tags again (access follows a tag just applied). @throws WpError */
    public static function syncTags(string $email): array
    {
        $out = self::client()->call('sync_tags', ['email' => strtolower(trim($email))]);
        self::forget($email);
        if (isset($out['courses'])) {
            $out['courses'] = array_values(array_map([self::class, 'course'], (array) $out['courses']));
        }

        return $out;
    }

    public static function forget(string $email): void
    {
        Cache::forget(self::key('u.' . md5(strtolower(trim($email)))));
    }

    public static function course(array $c): array
    {
        return [
            'id' => (int) ($c['id'] ?? 0), 'title' => (string) ($c['title'] ?? ''), 'url' => (string) ($c['url'] ?? ''),
            'access' => (bool) ($c['access'] ?? false), 'access_from' => (string) ($c['access_from'] ?? ''),
            'status' => (string) ($c['status'] ?? ''), 'steps_done' => (int) ($c['steps_done'] ?? 0), 'steps_total' => (int) ($c['steps_total'] ?? 0),
            'percent' => (int) ($c['percent'] ?? 0), 'completed_at' => (string) ($c['completed_at'] ?? ''), 'last_activity' => (string) ($c['last_activity'] ?? ''),
            'tags_needed' => array_values(array_map('strval', (array) ($c['tags_needed'] ?? []))),
        ];
    }
}
