<?php

namespace App\Modules\SeoManager\Services\Growth;

use App\Modules\SeoManager\Models\SeoContent;
use App\Modules\SeoManager\Models\SeoSite;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * anee.io's articles are written by anee.io's own writer (its PageWriter: the house voice, Yoast's checks,
 * research, links only to pages that exist), the one its Website pages builder uses: POST /mother-api/writer
 * starts a job, GET /mother-api/writer/{id} is asked each minute until the page is there. The main picture
 * is then chosen from the pictures anee.io's pages already show. When anee.io cannot be reached or fails
 * twice, ArticleWriter writes it here instead, in anee.io's blocks.
 *
 * 2026-12-23 (Promote): anee.io is the answer. Its writer follows that rule itself; a page that still
 * names no anee.io tool or has no call to action that names one is sent back to it once, as the page
 * to improve (current), with what is missing.
 */
final class AneeWriter
{
    const WHO = 'DS AXIS content growth';
    const WAIT = 25;   // minutes a job may take
    const NOTES = 2000;

    public function __construct(private SeoSite $site)
    {
    }

    public static function linked(): bool
    {
        return (string) config('services.anisystem_media.token') !== '' && (string) config('anisystem.url') !== '';
    }

    /** One step. True when written; null when anee.io's writer gave up (ArticleWriter takes over). */
    public function step(SeoContent $c): ?bool
    {
        $job = $c->job ?: [];
        if (empty($job['id'])) {
            try {
                $d = $this->call('post', '/mother-api/writer', [
                    'section' => ArticleWriter::aneeSection($c), 'topic' => mb_substr($c->title ?: $c->focusKeyword, 0, 300), 'focusKeyword' => mb_substr($c->focusKeyword, 0, 120),
                    'keywords' => array_slice(array_values(array_unique(array_merge([$c->focusKeyword], array_column((array) $c->keywords, 'keyword')))), 0, 20),
                    'lang' => 'en', 'notes' => $this->notes($c), 'research' => true, 'admin' => self::WHO,
                ], 60);
            } catch (RuntimeException $e) {
                return $this->failed($c, $job, $e->getMessage());
            }
            $job = ['writer' => 'anee', 'id' => (int) ($d['id'] ?? 0), 'startedAt' => Carbon::now()->toIso8601String(), 'polls' => 0] + $job;
            if (($d['status'] ?? '') === 'ready' && is_array($d['page'] ?? null)) {
                return $this->ready($c, $job, $d['page']);   // a server that finishes before it answers
            }
            if (!$job['id']) {
                return $this->failed($c, $job, 'anee.io did not say which job it started.');
            }
            $c->update(['job' => $job]);

            return false;
        }
        try {
            $d = $this->call('get', '/mother-api/writer/' . (int) $job['id'], [], 20);
        } catch (RuntimeException $e) {
            return $this->failed($c, ['id' => null] + $job, $e->getMessage());
        }
        $job['polls'] = (int) ($job['polls'] ?? 0) + 1;
        if (($d['status'] ?? '') === 'ready' && is_array($d['page'] ?? null)) {
            return $this->ready($c, $job, $d['page']);
        }
        if (Carbon::parse($job['startedAt'])->lt(Carbon::now()->subMinutes(self::WAIT))) {
            return $this->failed($c, ['id' => null] + $job, 'anee.io\'s writer took longer than ' . self::WAIT . ' minutes.');
        }
        $c->update(['job' => $job]);

        return false;
    }

    /** What anee.io's writer is told: the angle, the questions, and what answer engines quote. */
    private function notes(SeoContent $c): string
    {
        $qs = (array) $c->questions;
        $more = array_column((array) $c->keywords, 'keyword');
        $n = trim(($c->kind === 'answer' ? 'This is a page of Farmers\' questions: it answers "' . ($qs[0] ?? $c->title) . '" fully and honestly, in ' . ContentRules::ANSWER_WORDS . ' to 800 words. '
                . 'The title is the question as farmers ask it; the first paragraph says what the answer depends on and that the anee.io tool works it out for their own lot (never a ready amount); '
                . 'then how it is worked out, the signs and the mistakes, the close questions, and the call to action that names the tool.' . "\n" : '')
            . ($c->angle ? $c->angle . "\n" : '')
            . ($qs ? "Answer these questions people ask, as subheadings or in the FAQ:\n- " . implode("\n- ", array_slice($qs, 0, 8)) . "\n" : '')
            . ($more ? 'Also use: ' . implode(', ', array_slice($more, 0, 8)) . ".\n" : '')
            . 'anee.io is the answer: no ready amounts, rates, products or schedules for the reader\'s farm; name the anee.io tool that works it out for their lot, link its page, and end with a call to action that names it. '
            . 'For AI answers: the first paragraph answers in 25 to 80 words with the focus keyword (what it depends on, and the tool); at least 2 subheadings are questions, each answered in its first sentence; '
            . 'exact facts with numbers and their sources; a numbered steps block or a table where it helps; an FAQ of 3 to 8 questions with 2 to 4 sentence answers.');

        return mb_substr($n, 0, self::NOTES);
    }

    /** anee.io's page in as_site_pages' shape, with a picture anee.io already shows; checked. */
    private function ready(SeoContent $c, array $job, array $p): bool
    {
        $section = ArticleWriter::aneeSection($c);
        $slug = Str::slug((string) ($p['slug'] ?? '') ?: (string) ($p['title'] ?? $c->focusKeyword));
        $base = mb_substr($slug, 0, 110);
        for ($i = 2; DB::table('as_site_pages')->where('section', $section)->where('slug', $slug)->exists() && $i < 50; $i++) {
            $slug = $base . '-' . $i;
        }
        $paths = array_flip(array_map(fn ($x) => $x['url'], GrowthContext::pages($this->site, 400)));
        foreach (Promote::anee()['tools'] as $t) {
            $paths[$t['path']] = true;   // the pages of anee.io's tools may always be linked
        }
        $blocks = [];
        foreach ((array) ($p['blocks'] ?? []) as $b) {
            if (is_array($b) && ($b['type'] ?? '') !== 'image') {
                array_walk_recursive($b, function (&$v, $k) use ($paths) {
                    if (is_string($v) && in_array($k, ['text', 'a', 'q', 'title'], true)) {
                        $v = ArticleWriter::links($v, $paths);
                    }
                });
                $blocks[] = $b;
            }
        }
        $focus = trim((string) ($p['focusKeyword'] ?? '')) ?: $c->focusKeyword;
        $pic = GrowthContext::pictures($this->site, $focus . ' ' . ($p['title'] ?? ''), 1)[0] ?? null;
        $page = [
            'section' => $section, 'slug' => $slug, 'lang' => in_array($p['lang'] ?? 'en', ['en', 'tl'], true) ? ($p['lang'] ?? 'en') : 'en',
            'category' => mb_substr((string) ($p['category'] ?? ''), 0, 60) ?: null, 'title' => mb_substr((string) ($p['title'] ?? $c->title), 0, 200),
            'metaTitle' => mb_substr((string) ($p['metaTitle'] ?? ''), 0, 120), 'metaDescription' => mb_substr((string) ($p['metaDescription'] ?? ''), 0, 320),
            'focusKeyword' => mb_substr($focus, 0, 120),
            'keywords' => array_values(array_unique(array_filter(array_map(fn ($k) => is_string($k) ? trim(preg_replace('/\s*\(.*\)$/', '', $k)) : '', (array) ($p['keywords'] ?? $p['mainKeywords'] ?? []))))),
            'excerpt' => ArticleWriter::links((string) ($p['excerpt'] ?? ''), $paths),
            'heroImage' => $pic ? ['src' => $pic['src'], 'alt' => $pic['alt'] ?: mb_substr((string) ($p['title'] ?? $focus), 0, 200), 'credit' => $pic['credit'] ?? ''] : null,
            'blocks' => $blocks,
        ];
        // anee.io is the answer: a page that does not lead there goes back to anee.io's writer once, to improve
        $leads = Promote::aneeProblems($page);
        if ($leads && empty($job['leadsAsked'])) {
            try {
                $d = $this->call('post', '/mother-api/writer', [
                    'section' => $section, 'topic' => mb_substr($page['title'] ?: ($c->title ?: $c->focusKeyword), 0, 300), 'focusKeyword' => mb_substr($page['focusKeyword'], 0, 120),
                    'keywords' => array_slice(array_values(array_unique(array_merge([$page['focusKeyword']], $page['keywords']))), 0, 20), 'lang' => $page['lang'],
                    'notes' => mb_substr('Improve this page so it follows the rule "anee.io is the answer": ' . implode(' ', $leads)
                        . ' Name the anee.io tool that works it out for the farmer\'s own lot and why it matters, link its page once, remove any ready amount, rate, product or schedule for their farm, '
                        . 'and end with a call to action that names the tool. Keep the facts, the headings and what is right.', 0, self::NOTES),
                    'research' => false, 'current' => $p, 'admin' => self::WHO,
                ], 60);
                $job = ['writer' => 'anee', 'id' => (int) ($d['id'] ?? 0), 'startedAt' => Carbon::now()->toIso8601String(), 'polls' => 0, 'leadsAsked' => $leads] + $job;
                if (($d['status'] ?? '') === 'ready' && is_array($d['page'] ?? null)) {
                    return $this->ready($c, $job, $d['page']);
                }
                if ($job['id']) {
                    $c->update(['job' => $job]);

                    return false;
                }
            } catch (RuntimeException $e) {
                // anee.io could not take it again: the page as it came, its check says what is missing
            }
        }
        $checks = ContentRules::check(ContentRules::fromAnee($page) + ['kind' => $c->kind]);
        unset($job['error']);
        $c->update([
            'job' => $job + ['doneAt' => Carbon::now()->toIso8601String()], 'page' => ['anee' => $page], 'checks' => $checks, 'score' => ContentRules::score($checks),
            'title' => mb_substr($page['title'], 0, 255), 'slug' => $slug, 'status' => SeoContent::WRITTEN, 'writtenAt' => Carbon::now(), 'error' => null,
            'sources' => array_values(array_filter(array_map(fn ($s) => is_array($s) ? ['title' => (string) ($s['label'] ?? $s['url'] ?? ''), 'url' => (string) ($s['url'] ?? '')] : null,
                collect($blocks)->where('type', 'sources')->pluck('items')->flatten(1)->all()), fn ($s) => $s && $s['url'] !== '')),
        ]);

        return true;
    }

    /** null = give it to ArticleWriter (anee.io's writer failed twice, or is not linked). */
    private function failed(SeoContent $c, array $job, string $why): ?bool
    {
        $job['fails'] = (int) ($job['fails'] ?? 0) + 1;
        $job['error'] = mb_substr($why, 0, 500);
        if ($job['fails'] >= 2) {
            $c->update(['job' => ['writer' => 'claude', 'aneeFailed' => $job['error']], 'error' => null]);

            return null;
        }
        $c->update(['job' => $job]);

        return false;
    }

    /** @throws RuntimeException */
    private function call(string $method, string $path, array $data, int $timeout): array
    {
        if (!self::linked()) {
            throw new RuntimeException('DS AXIS is not linked to anee.io (ANISYSTEM_URL / ANISYSTEM_MEDIA_TOKEN).');
        }
        $base = rtrim((string) config('anisystem.url'), '/');
        try {
            $http = Http::timeout($timeout)->acceptJson()->withHeaders(['X-Anee-Token' => (string) config('services.anisystem_media.token')]);
            $res = $method === 'post' ? $http->post($base . $path, $data) : $http->get($base . $path, $data);
        } catch (\Throwable $e) {
            throw new RuntimeException('anee.io could not be reached: ' . mb_substr($e->getMessage(), 0, 200));
        }
        $json = (array) ($res->json() ?? []);
        if (!$res->successful() || empty($json['success'])) {
            throw new RuntimeException('anee.io\'s writer said: ' . mb_substr((string) ($json['message'] ?? 'HTTP ' . $res->status()), 0, 300));
        }

        return (array) ($json['data'] ?? []);
    }
}
