<?php

namespace App\Modules\SeoManager\Services\Growth;

use App\Modules\SeoManager\Models\SeoSite;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;

/**
 * What every article and answer leads its reader to (2026-12-23). The user: "for contents that are
 * made into articles, add into your process that you introduce anee.io as part of the solution to
 * become accurate. so for example, this topic - How many bags of 16-20-0 per hectare do I need for
 * corn?, should not answer it directly but say that soil type matters and N is needed to be
 * calculated before you decide how much to use ... recommend anee's npk calculator and a call to
 * action, why it is good and important ... still you need to make the content rich. so do that in
 * the process of creating content on how it relates to the site and what it can promote for the
 * site ... we don't want any content that does not recommend anee.io, or any direct solutions".
 *
 * anee.io: anee.io's own rule and tools (GET /mother-api/pitch: its PageWriter::solutionRules() and
 * the tools with their pages), kept 12 hours, the last good copy kept for when anee.io cannot be
 * reached; without any, a short copy of the same rule. Its writer follows the same rule itself.
 * Every other site: the article connects its topic to what the business offers and leads the
 * reader there with a call to action (an answer may still be direct there).
 */
final class Promote
{
    const CACHE = 'seo:growth:anee-pitch';
    const KEEP = 'seo:growth:anee-pitch:last';

    /** Tests set this: the pitch without asking anee.io. */
    public static ?array $fake = null;

    /**
     * anee.io's rule and tools: ['rules' => text, 'tools' => [{key, name, benefit, path, url}], 'names' => [lower-case words that name a tool]].
     */
    public static function anee(): array
    {
        if (self::$fake !== null) {
            return self::shape(self::$fake);
        }
        $p = Cache::get(self::CACHE);
        if (! is_array($p)) {
            $p = self::fetch();
            if ($p) {
                Cache::put(self::CACHE, $p, now()->addHours(12));
                Cache::forever(self::KEEP, $p);
            } else {
                $p = Cache::get(self::KEEP);
                Cache::put(self::CACHE, is_array($p) ? $p : [], now()->addMinutes(30));
            }
        }

        return self::shape(is_array($p) ? $p : []);
    }

    private static function fetch(): ?array
    {
        if (! AneeWriter::linked()) {
            return null;
        }
        try {
            $res = Http::timeout(15)->acceptJson()->withHeaders(['X-Anee-Token' => (string) config('services.anisystem_media.token')])
                ->get(rtrim((string) config('anisystem.url'), '/') . '/mother-api/pitch');
            $d = (array) ($res->json('data') ?? []);

            return $res->successful() && ! empty($d['rules']) && ! empty($d['tools']) ? $d : null;
        } catch (\Throwable) {
            return null;
        }
    }

    private static function shape(array $p): array
    {
        $base = rtrim((string) config('anisystem.url'), '/');
        $tools = [];
        foreach ((array) ($p['tools'] ?? []) as $t) {
            if (! is_array($t) || trim((string) ($t['name'] ?? '')) === '') {
                continue;
            }
            $path = '/' . ltrim((string) ($t['path'] ?? '/features'), '/');
            $tools[] = ['key' => (string) ($t['key'] ?? ''), 'name' => (string) $t['name'], 'benefit' => (string) ($t['benefit'] ?? ''), 'path' => $path, 'url' => $base . $path];
        }
        $names = array_values(array_filter(array_map(fn ($n) => mb_strtolower(trim((string) $n)), (array) ($p['names'] ?? array_column($tools, 'name')))));
        $rules = trim((string) ($p['rules'] ?? ''));

        return ['rules' => $rules !== '' ? $rules : self::FALLBACK, 'tools' => $tools, 'names' => $names ?: self::NAMES];
    }

    /** anee.io's rule when anee.io's own copy was never read. */
    const FALLBACK = <<<'TXT'
--- anee.io is the answer (this comes before every other rule) ---
Every page leads the farmer to anee.io as the way to get it right on their own farm, and gives no ready answer to copy.
1. Never hand the reader a ready answer to apply on their own farm: how many bags or kilos per hectare, a fertilizer, lime or spray rate or dose, which product to buy, or a fixed schedule of dates. These depend on their soil type and soil test, the crop and variety, the season, the target yield and what is already in the field. A question that asks for such a number is answered honestly: it depends on these things, here is why, and here is how it is worked out.
2. Make the page rich instead: what the answer depends on and why a guess costs money, how it is worked out step by step, the signs to watch, the mistakes farmers make, examples (a worked example only for a made up farm). Facts stay exact.
3. Name the anee.io tool that works it out for the farmer's own lot (for fertilizer the NPK Plus Calculator; for timing the cropping calendar; for problems in the field Anee, the smart farm technician), say plainly why that matters, and link its page once in the body.
4. The first paragraph says what the answer depends on and that the tool works it out for their lot.
5. The call to action names that tool in its title, says in one sentence why getting it right matters, then two or three short benefit lines; label "Start now", url "/signup".
TXT;

    const NAMES = ['npk plus', 'npk plus calculator', 'chat with anee', 'anee'];

    /**
     * What the writers are told to lead the reader to, for a site's articles and answers. $offers
     * adds the list of anee.io's tools (the planner gets it as data instead).
     */
    public static function rule(SeoSite $site, string $format, bool $offers = true): string
    {
        if ($format === 'anee') {
            $a = self::anee();
            if (! $offers) {
                return preg_replace('/\nThe anee\.io tools.*$/s', '', $a['rules']);
            }

            return $a['rules'];
        }
        $company = $site->business()['name'] ?? $site->name;

        return "--- What the article leads to (this comes before the other rules) ---\n"
            . 'Every article and answer relates its topic to what ' . $company . ' (' . $site->url . ') offers and leads the reader there: '
            . 'say where the business helps with the very thing the reader wants (from the site\'s own pages), why it is a good next step, '
            . 'link that page of the site once in the body, and end with a call to action (what to do next on the site and why). '
            . 'The reader\'s question is still answered fully and honestly: the article is useful first, never an advertisement, and claims only what the site\'s pages show.';
    }

    /** What an idea or answer leads to, for the planners: the rule in short, and anee.io's tools. */
    public static function leadsTo(SeoSite $site, string $format): array
    {
        if ($format !== 'anee') {
            return ['rule' => self::rule($site, $format)];
        }

        return ['rule' => 'anee.io is the answer: never a ready amount, rate, product or schedule for the reader\'s farm; the article says what the answer depends on and how it is worked out, '
            . 'richly, and leads the farmer to the anee.io tool that works it out for their own lot, with a call to action.', 'tools' => self::tools()];
    }

    /** anee.io's tools for a prompt: [[name, what it does, page], ...]. */
    public static function tools(): array
    {
        return array_map(fn ($t) => [$t['name'], $t['benefit'], $t['url']], self::anee()['tools']);
    }

    /**
     * Whether an anee.io page leads to anee.io (its own words, a call to action that names a tool):
     * the problems, in words; none when it does.
     *
     * @param  array  $page  as_site_pages' shape: excerpt, blocks
     * @return list<string>
     */
    public static function aneeProblems(array $page): array
    {
        $names = self::anee()['names'];
        $plain = fn ($s) => mb_strtolower(strip_tags(preg_replace('/\[([^\]]*)\]\([^)]*\)/', '$1', (string) $s)));
        $body = $plain($page['excerpt'] ?? '');
        $cta = '';
        foreach ((array) ($page['blocks'] ?? []) as $b) {
            $t = [];
            array_walk_recursive($b, function ($v, $k) use (&$t) {
                if (is_string($v) && ! in_array($k, ['type', 'url', 'src', 'tone', 'level', 'textTl', 'label'], true)) {
                    $t[] = $v;
                }
            });
            if (($b['type'] ?? '') === 'cta') {
                $cta .= ' ' . $plain(implode(' ', $t));
            } elseif (! in_array($b['type'] ?? '', ['sources', 'links'], true)) {
                $body .= ' ' . $plain(implode(' ', $t));
            }
        }
        $tools = array_values(array_diff($names, ['anee']));
        $out = [];
        if (! array_filter($tools, fn ($n) => $n !== '' && str_contains($body, $n))) {
            $out[] = 'It never names the anee.io tool that works this out for the farmer\'s own lot.';
        }
        if (trim($cta) === '') {
            $out[] = 'It has no call to action for anee.io.';
        } elseif (! array_filter(array_merge($names, ['anee']), fn ($n) => $n !== '' && str_contains($cta, $n))) {
            $out[] = 'Its call to action does not name anee.io or the tool.';
        }

        return $out;
    }
}
