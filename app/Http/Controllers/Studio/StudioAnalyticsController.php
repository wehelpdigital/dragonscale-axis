<?php

namespace App\Http\Controllers\Studio;

use App\Models\StudioAccount;
use App\Models\StudioBrand;
use App\Models\StudioPostTarget;
use App\Services\Studio\StudioBestTime;
use App\Services\Studio\StudioGroupShares;
use App\Services\Studio\StudioInsights;
use App\Services\Studio\StudioProfilePostReads;
use App\Services\Studio\StudioText;
use Carbon\Carbon;
use Illuminate\Http\Request;

/**
 * Post results: the numbers each platform gave back for the posts that went
 * out from the Studio, side by side, with what worked and what did not.
 *
 * Platforms differ a lot in how many views a post gets, so a post is judged
 * against its own platform: its score is its engagement rate (likes, comments,
 * shares and saves per view) over that platform's average, or its
 * engagements over the platform's average when the platform gives no views.
 */
class StudioAnalyticsController extends StudioBaseController
{
    public const RANGES = [7, 30, 90];

    /** A post younger than this is not called a flop yet. */
    public const SETTLE_HOURS = 24;

    public function index()
    {
        if (! $this->installed()) {
            return view('studio.not-installed');
        }

        return view('studio.analytics', [
            'brands' => StudioBrand::active()->visibleTo($this->uid())->ordered()->get(),
            'platforms' => \App\Services\Studio\Platforms\StudioPlatforms::offered(),
            'installed' => StudioInsights::installed(),
            'textAi' => StudioText::available(),
            'metaInsights' => StudioInsights::metaInsightsOn(),
            'bestTimes' => $this->bestTimes(),
            'bestTimeMin' => StudioBestTime::MIN_RESULTS,
            'routes' => $this->routes() + [
                'data' => route('studio-analytics.data'),
                'refresh' => route('studio-analytics.refresh'),
                'ai' => route('studio-analytics.ai'),
                'show' => route('studio-scheduler.show'),
            ],
        ]);
    }

    /**
     * The "Best times" card (2026-12-14): for each connected account, the hours
     * its posts do best at (StudioBestTime) and the next time it would pick.
     */
    private function bestTimes(): array
    {
        $platforms = \App\Services\Studio\Platforms\StudioPlatforms::offered();
        $engine = new StudioBestTime();
        $out = [];
        $accounts = StudioAccount::active()->forUser($this->uid())->with('brand')
            ->whereIn('platform', array_keys($platforms))->orderBy('brandId')->orderBy('platform')->limit(40)->get();
        foreach ($accounts as $a) {
            try {
                $sum = $engine->summary($a);
            } catch (\Throwable $e) {
                report($e);
                continue;
            }
            $p = $platforms[$a->platform] ?? [];
            $out[] = [
                'name' => (string) ($a->name ?: $a->username ?: ($p['label'] ?? $a->platform)),
                'platform' => (string) ($p['label'] ?? $a->platform),
                'icon' => (string) ($p['icon'] ?? 'bx-globe'),
                'brand' => (string) optional($a->brand)->name,
                'noNumbers' => ($p['app'] ?? '') === 'extension', // posted through the Sharer extension: no numbers come back
                'results' => $sum['results'],
                'from' => $sum['from'],
                'slots' => $sum['slots'],
                'next' => $sum['next']['at']->format('D, M j, g:i A'),
                'reason' => $sum['next']['reason'],
            ];
        }

        return $out;
    }

    /** ?days=7|30|90&brand=&platform= */
    public function data(Request $request)
    {
        return $this->ok($this->build($request));
    }

    public function refresh(Request $request)
    {
        @set_time_limit(300);
        $days = $this->days($request);
        $n = StudioInsights::refreshNow($this->uid(), $days);
        // 2026-12-30: the Facebook profile's posts are read on Facebook by the Sharer extension
        $asked = StudioInsights::installed() ? StudioProfilePostReads::ask($this->uid(), $days) : 0;
        $said = [];
        if ($n > 0) {
            $said[] = 'Read the numbers of ' . $n . ' post' . ($n === 1 ? '' : 's') . ' again.';
        }
        if ($asked > 0) {
            $said[] = $asked . ' post' . ($asked === 1 ? '' : 's') . ' on your Facebook profile ' . ($asked === 1 ? 'is' : 'are') . ' read by the Sharer extension at its next turns (in your sharing hours, at most '
                . StudioGroupShares::READS_PER_DAY . ' reads a day).';
        }

        return $this->ok(['read' => $n, 'asked' => $asked], $said ? implode(' ', $said) : 'Everything was read in the last few minutes already.');
    }

    /** The AI's read of the numbers: what works, what does not, what to try next. */
    public function ai(Request $request)
    {
        if (! StudioText::available()) {
            return $this->fail('Add an AI key in Studio > Settings first.');
        }
        $d = $this->build($request);
        if (count($d['rows']) < 3) {
            return $this->fail('There are too few posts with numbers yet. Ask again once a few more have gone out.');
        }
        $lines = [];
        $lines[] = 'Period: last ' . $d['days'] . ' days. Posts: ' . $d['totals']['posts'] . '. Views: ' . $d['totals']['views'] . '. Engagements: ' . $d['totals']['engagements'] . '.';
        foreach ($d['platforms'] as $p) {
            $lines[] = $p['label'] . ': ' . $p['posts'] . ' posts, avg views ' . ($p['avgViews'] ?? 'n/a') . ', avg engagements ' . $p['avgEng'] . ', engagement rate ' . ($p['rate'] !== null ? $p['rate'] . '%' : 'n/a') . '.';
        }
        $describe = fn ($r) => '- [' . $r['platformLabel'] . ', ' . ($r['brand'] ?: 'no company') . ', ' . ($r['kind'] ?: 'post') . ($r['seconds'] ? ' ' . $r['seconds'] . 's' : '') . ', ' . $r['weekday'] . ' ' . $r['hour'] . ':00] '
            . 'views ' . ($r['views'] ?? 'n/a') . ', likes ' . ($r['likes'] ?? 0) . ', comments ' . ($r['comments'] ?? 0) . ', shares ' . ($r['shares'] ?? 0) . ', score ' . $r['score'] . 'x its platform average. Caption: "' . mb_substr(str_replace("\n", ' ', $r['caption']), 0, 160) . '"';
        $lines[] = "\nBest posts:";
        foreach ($d['best'] as $r) {
            $lines[] = $describe($r);
        }
        $lines[] = "\nWeakest posts:";
        foreach ($d['worst'] as $r) {
            $lines[] = $describe($r);
        }
        if ($d['patterns']) {
            $lines[] = "\nPatterns found:";
            foreach ($d['patterns'] as $p) {
                $lines[] = '- ' . $p['title'] . ': ' . $p['text'];
            }
        }
        $system = 'You are a social media analyst for a small Philippine company that posts short videos and photos to Facebook, Instagram, YouTube, TikTok, LinkedIn and X.'
            . "\nFrom the numbers given ONLY, write 4 to 6 short bullet points in plain words: what works, what does not, and 2 concrete things to try next week."
            . "\nCompare posts within the same platform (views differ a lot between platforms). Say when there are too few posts to be sure. No made-up numbers. Plain text bullets starting with \"- \", no headings, no markdown bold.";
        try {
            $text = trim(StudioText::complete($system, implode("\n", $lines), 900, 0.4));
        } catch (\RuntimeException $e) {
            return $this->fail($e->getMessage(), 422);
        }

        return $this->ok(['text' => str_replace(['**', '__'], '', $text)], 'Done');
    }

    // ------------------------------------------------------------------

    private function days(Request $request): int
    {
        $days = (int) $request->input('days', 30);

        return in_array($days, self::RANGES, true) ? $days : 30;
    }

    private function build(Request $request): array
    {
        $days = $this->days($request);
        $now = now('Asia/Manila');
        $since = $now->copy()->subDays($days)->startOfDay();
        $platforms = (array) config('studio.platforms');

        $q = StudioPostTarget::active()->forUser($this->uid())->with(['post.brand', 'post.media', 'account'])
            ->where('status', 'published')->where('publishedAt', '>=', $since);
        if ($request->filled('platform') && array_key_exists((string) $request->input('platform'), $platforms)) {
            $q->where('platform', (string) $request->input('platform'));
        }
        if ($request->filled('brand')) {
            $brand = (int) $request->input('brand');
            $q->whereHas('post', fn ($p) => $p->where('brandId', $brand));
        }
        $targets = $q->orderByDesc('publishedAt')->limit(600)->get()->filter(fn ($t) => $t->post && $t->post->delete_status === 'active');

        $rows = $targets->map(function (StudioPostTarget $t) use ($platforms, $now) {
            $m = StudioInsights::installed() && is_array($t->metrics) ? $t->metrics : [];
            $post = $t->post;
            $media = $post->media;
            $caption = $t->captionText();
            $eng = StudioInsights::engagements($m);
            $views = isset($m['views']) ? (int) $m['views'] : null;
            $at = $t->publishedAt->copy()->timezone('Asia/Manila');

            return [
                'id' => $t->id,
                'postId' => $post->id,
                'platform' => $t->platform,
                'platformLabel' => $platforms[$t->platform]['label'] ?? $t->platform,
                'account' => $t->account ? $t->account->displayName() : '',
                'brandId' => $post->brandId,
                'brand' => optional($post->brand)->name,
                'thumb' => $media ? $media->thumbUrl() : null,
                'kind' => $media ? $media->kind : null,
                'seconds' => $media && $media->durationMs ? (int) round($media->durationMs / 1000) : null,
                'caption' => $caption,
                'excerpt' => \Illuminate\Support\Str::limit(preg_replace('/\s+/u', ' ', $caption), 90) ?: '(no caption)',
                'question' => str_contains($caption, '?'),
                'hashtags' => preg_match_all('/#[\p{L}\p{N}_]+/u', $caption),
                'publishedAt' => $at->format('M j, g:i A'),
                'date' => $at->format('Y-m-d'),
                'weekday' => $at->format('l'),
                'hour' => (int) $at->format('G'),
                'ageHours' => (int) $at->diffInHours($now, true),
                'url' => $t->externalUrl,
                'has' => $m !== [],
                'views' => $views,
                'reach' => isset($m['reach']) ? (int) $m['reach'] : null,
                'likes' => isset($m['likes']) ? (int) $m['likes'] : null,
                'comments' => isset($m['comments']) ? (int) $m['comments'] : null,
                'shares' => isset($m['shares']) ? (int) $m['shares'] : null,
                'saves' => isset($m['saves']) ? (int) $m['saves'] : null,
                'engagements' => $eng,
                'rate' => $views ? round($eng / max(1, $views) * 100, 2) : null,
                'note' => StudioInsights::installed() ? $t->metricsNote : null,
                'readAt' => StudioInsights::installed() && $t->metricsAt ? $t->metricsAt->diffForHumans() : null,
                'score' => null,
            ];
        })->values()->all();

        // each platform's averages, then each post against its own platform
        $byPlatform = [];
        foreach ($rows as $r) {
            $byPlatform[$r['platform']][] = $r;
        }
        $platformRows = [];
        foreach ($byPlatform as $key => $list) {
            $with = array_values(array_filter($list, fn ($r) => $r['has']));
            $viewed = array_values(array_filter($with, fn ($r) => $r['views'] !== null && $r['views'] > 0));
            $views = array_sum(array_map(fn ($r) => (int) $r['views'], $viewed));
            $eng = array_sum(array_map(fn ($r) => $r['engagements'], $with));
            $engViewed = array_sum(array_map(fn ($r) => $r['engagements'], $viewed));
            $platformRows[$key] = [
                'key' => $key,
                'label' => $platforms[$key]['label'] ?? $key,
                'icon' => $platforms[$key]['icon'] ?? 'bx-globe',
                'color' => $platforms[$key]['color'] ?? '#74788d',
                'posts' => count($list),
                'measured' => count($with),
                'views' => $viewed ? $views : null,
                'engagements' => $eng,
                'avgViews' => $viewed ? (int) round($views / count($viewed)) : null,
                'avgEng' => $with ? round($eng / count($with), 1) : 0,
                'rate' => $views > 0 ? round($engViewed / $views * 100, 2) : null,
                'note' => collect($list)->pluck('note')->filter()->countBy()->sortDesc()->keys()->first(),
            ];
        }
        // a platform with one post has nothing to compare it with: that post is judged against all of them
        $all = array_values(array_filter($rows, fn ($r) => $r['has']));
        $allViewed = array_values(array_filter($all, fn ($r) => $r['views'] !== null && $r['views'] > 0));
        $allViews = array_sum(array_map(fn ($r) => (int) $r['views'], $allViewed));
        $overall = [
            'rate' => $allViews > 0 ? round(array_sum(array_map(fn ($r) => $r['engagements'], $allViewed)) / $allViews * 100, 2) : null,
            'avgEng' => $all ? round(array_sum(array_map(fn ($r) => $r['engagements'], $all)) / count($all), 1) : 0,
        ];
        foreach ($rows as &$r) {
            if (! $r['has']) {
                continue;
            }
            $p = $platformRows[$r['platform']]['measured'] >= 2 ? $platformRows[$r['platform']] : $overall;
            if ($r['rate'] !== null && $p['rate']) {
                $r['score'] = round($r['rate'] / $p['rate'], 2);
            } elseif ($p['avgEng'] > 0) {
                $r['score'] = round($r['engagements'] / $p['avgEng'], 2);
            } else {
                $r['score'] = $r['engagements'] > 0 ? 1.0 : 0.0;
            }
        }
        unset($r);

        $scored = array_values(array_filter($rows, fn ($r) => $r['score'] !== null));
        usort($scored, fn ($a, $b) => [$b['score'], $b['engagements']] <=> [$a['score'], $a['engagements']]);
        // the top half at most (five at most), so a short list still has both ends
        $best = array_slice($scored, 0, min(5, (int) ceil(count($scored) / 2)));
        $settled = array_values(array_filter($scored, fn ($r) => $r['ageHours'] >= self::SETTLE_HOURS && ! in_array($r['id'], array_column($best, 'id'), true)));
        $worst = array_slice(array_reverse($settled), 0, 5);

        // by day: views and engagements of the posts published that day
        $series = [];
        for ($d = $since->copy(); $d->lte($now); $d->addDay()) {
            $series[$d->format('Y-m-d')] = ['date' => $d->format('M j'), 'views' => 0, 'engagements' => 0, 'posts' => 0];
        }
        foreach ($rows as $r) {
            if (isset($series[$r['date']])) {
                $series[$r['date']]['views'] += (int) $r['views'];
                $series[$r['date']]['engagements'] += $r['engagements'];
                $series[$r['date']]['posts']++;
            }
        }

        $measured = array_values(array_filter($rows, fn ($r) => $r['has']));
        $views = array_sum(array_map(fn ($r) => (int) $r['views'], $measured));
        $eng = array_sum(array_map(fn ($r) => $r['engagements'], $measured));
        $engViewed = array_sum(array_map(fn ($r) => $r['views'] ? $r['engagements'] : 0, $measured));
        $bestPlatform = collect($platformRows)->filter(fn ($p) => $p['measured'] > 0)->sortByDesc(fn ($p) => $p['avgViews'] ?? $p['avgEng'])->first();

        return [
            'days' => $days,
            'totals' => [
                'posts' => count(array_unique(array_column($rows, 'postId'))),
                'live' => count($rows),
                'measured' => count($measured),
                'views' => $views,
                'engagements' => $eng,
                'rate' => $views > 0 ? round($engViewed / $views * 100, 2) : null,
                'bestPlatform' => $bestPlatform ? $bestPlatform['label'] : null,
            ],
            'platforms' => array_values($platformRows),
            'series' => array_values($series),
            'best' => $best,
            'worst' => $worst,
            'patterns' => $this->patterns($scored),
            'rows' => $rows,
        ];
    }

    /**
     * What tends to do better, from the scored posts: photo or video, the
     * time of day, the weekday, video length, a question in the caption, the
     * company. A pattern needs at least two posts on each side.
     */
    private function patterns(array $scored): array
    {
        $out = [];
        $avg = fn (array $list) => $list ? array_sum(array_column($list, 'score')) / count($list) : 0;
        $compare = function (string $title, array $groups, string $unit) use (&$out, $avg) {
            $groups = array_filter($groups, fn ($g) => count($g) >= 2);
            if (count($groups) < 2) {
                return;
            }
            $scores = array_map($avg, $groups);
            arsort($scores);
            $top = array_key_first($scores);
            $low = array_key_last($scores);
            if ($scores[$low] <= 0 && $scores[$top] <= 0) {
                return;
            }
            $times = $scores[$low] > 0 ? round($scores[$top] / $scores[$low], 1) : null;
            if ($times !== null && $times < 1.2) {
                return; // no real difference
            }
            $out[] = [
                'title' => $title,
                'text' => $top . ' did ' . ($times !== null ? $times . '× better than ' : 'better than ') . $low . ' (' . count($groups[$top]) . ' and ' . count($groups[$low]) . ' ' . $unit . ').',
                'best' => $top,
            ];
        };

        $kind = ['Videos' => [], 'Photos' => []];
        $time = ['Mornings (6–11 AM)' => [], 'Midday (11 AM–2 PM)' => [], 'Afternoons (2–6 PM)' => [], 'Evenings (6–10 PM)' => [], 'Late night (10 PM–6 AM)' => []];
        $day = [];
        $length = ['Under 15 s' => [], '15–30 s' => [], '30–60 s' => [], 'Over 60 s' => []];
        $question = ['Captions with a question' => [], 'Captions without one' => []];
        $brand = [];
        foreach ($scored as $r) {
            if ($r['kind'] === 'video') {
                $kind['Videos'][] = $r;
            } elseif ($r['kind'] === 'image') {
                $kind['Photos'][] = $r;
            }
            $h = $r['hour'];
            $slot = match (true) {
                $h >= 6 && $h < 11 => 'Mornings (6–11 AM)',
                $h >= 11 && $h < 14 => 'Midday (11 AM–2 PM)',
                $h >= 14 && $h < 18 => 'Afternoons (2–6 PM)',
                $h >= 18 && $h < 22 => 'Evenings (6–10 PM)',
                default => 'Late night (10 PM–6 AM)',
            };
            $time[$slot][] = $r;
            $day[$r['weekday'] . 's'][] = $r;
            if ($r['kind'] === 'video' && $r['seconds']) {
                $s = $r['seconds'];
                $length[$s < 15 ? 'Under 15 s' : ($s < 30 ? '15–30 s' : ($s <= 60 ? '30–60 s' : 'Over 60 s'))][] = $r;
            }
            $question[$r['question'] ? 'Captions with a question' : 'Captions without one'][] = $r;
            if ($r['brand']) {
                $brand[$r['brand']][] = $r;
            }
        }
        $compare('Video or photo', $kind, 'posts');
        $compare('Time of day', $time, 'posts');
        $compare('Day of the week', $day, 'posts');
        $compare('Video length', $length, 'videos');
        $compare('Asking a question', $question, 'posts');
        $compare('Company', $brand, 'posts');

        return $out;
    }
}
