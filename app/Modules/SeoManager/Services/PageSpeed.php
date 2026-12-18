<?php

namespace App\Modules\SeoManager\Services;

use Illuminate\Support\Facades\Http;
use RuntimeException;

/**
 * Google PageSpeed Insights (v5) for one page on a phone: Core Web Vitals from real Chrome
 * users when Google has them (the field data, 28 days), else the lab test's numbers, the
 * performance score, and the biggest savings it suggests. Needs an API key (free, Google
 * Cloud > APIs & Services > Credentials, with the PageSpeed Insights API turned on).
 */
final class PageSpeed
{
    const API = 'https://www.googleapis.com/pagespeedonline/v5/runPagespeed';

    /** Google's thresholds: [good up to, poor from]. */
    const LIMITS = ['lcp' => [2500, 4000], 'inp' => [200, 500], 'cls' => [0.1, 0.25], 'tbt' => [200, 600]];

    public function __construct(private string $key)
    {
    }

    /**
     * @return array{score: ?int, source: string, lcp: ?float, inp: ?float, cls: ?float, tbt: ?float, verdict: string, fixes: string[]}
     */
    public function test(string $url): array
    {
        $res = Http::timeout((int) config('seo.speed.timeout', 90))->acceptJson()->get(self::API, [
            'url' => $url, 'strategy' => 'mobile', 'category' => 'performance', 'key' => $this->key,
        ]);
        if (!$res->successful()) {
            $msg = (string) ($res->json('error.message') ?: 'PageSpeed Insights answered ' . $res->status() . '.');
            throw new RuntimeException(mb_substr($msg, 0, 200));
        }

        return self::read((array) $res->json());
    }

    /** The numbers of one PageSpeed answer. */
    public static function read(array $j): array
    {
        $field = $j['loadingExperience']['metrics'] ?? [];
        $audits = $j['lighthouseResult']['audits'] ?? [];
        $score = $j['lighthouseResult']['categories']['performance']['score'] ?? null;

        $fLcp = $field['LARGEST_CONTENTFUL_PAINT_MS']['percentile'] ?? null;
        $fInp = $field['INTERACTION_TO_NEXT_PAINT']['percentile'] ?? null;
        $fCls = $field['CUMULATIVE_LAYOUT_SHIFT_SCORE']['percentile'] ?? null;
        $hasField = $fLcp !== null || $fInp !== null || $fCls !== null;

        $out = [
            'score' => $score !== null ? (int) round((float) $score * 100) : null,
            'source' => $hasField ? 'field' : 'lab',
            'lcp' => $hasField ? ($fLcp !== null ? (float) $fLcp : null) : self::num($audits['largest-contentful-paint']['numericValue'] ?? null),
            'inp' => $hasField && $fInp !== null ? (float) $fInp : null,
            'cls' => $hasField ? ($fCls !== null ? round((float) $fCls / 100, 3) : null) : self::num($audits['cumulative-layout-shift']['numericValue'] ?? null, 3),
            'tbt' => self::num($audits['total-blocking-time']['numericValue'] ?? null),
            'fixes' => [],
        ];

        // the suggestions that save the most time, biggest first
        $opps = [];
        foreach ($audits as $a) {
            $save = (float) ($a['details']['overallSavingsMs'] ?? 0);
            if (($a['details']['type'] ?? '') === 'opportunity' && $save >= 300 && !empty($a['title'])) {
                $opps[] = [$save, $a['title'] . ' (saves about ' . round($save / 1000, 1) . ' s)'];
            }
        }
        usort($opps, fn ($a, $b) => $b[0] <=> $a[0]);
        $out['fixes'] = array_slice(array_column($opps, 1), 0, 5);
        $out['verdict'] = self::verdict($out);

        return $out;
    }

    /** good | needs_work | poor: the worst of the metrics measured. */
    public static function verdict(array $m): string
    {
        $worst = 'good';
        foreach (['lcp', 'inp', 'cls', 'tbt'] as $k) {
            if ($k === 'tbt' && $m['source'] === 'field') {
                continue;   // a lab number: only when there is no field data
            }
            $v = $m[$k] ?? null;
            if ($v === null) {
                continue;
            }
            [$good, $poor] = self::LIMITS[$k];
            if ($v >= $poor) {
                return 'poor';
            }
            if ($v > $good) {
                $worst = 'needs_work';
            }
        }
        if ($worst === 'good' && $m['source'] === 'lab' && $m['score'] !== null && $m['score'] < 50) {
            $worst = 'needs_work';
        }

        return $worst;
    }

    /** "LCP 3.1 s, INP 240 ms, CLS 0.12" */
    public static function describe(array $m): string
    {
        return implode(', ', array_filter([
            $m['lcp'] !== null ? 'loads its main content in ' . round($m['lcp'] / 1000, 1) . ' s (LCP; good is under 2.5 s)' : null,
            $m['inp'] !== null ? 'answers a tap in ' . (int) $m['inp'] . ' ms (INP; good is under 200 ms)' : null,
            $m['cls'] !== null ? 'moves around by ' . $m['cls'] . ' while loading (CLS; good is under 0.1)' : null,
            $m['source'] === 'lab' && $m['tbt'] !== null ? 'is blocked for ' . (int) $m['tbt'] . ' ms by scripts (good is under 200 ms)' : null,
            $m['score'] !== null ? 'phone speed score ' . $m['score'] . '/100' : null,
        ]));
    }

    private static function num($v, int $dec = 0): ?float
    {
        return is_numeric($v) ? round((float) $v, $dec) : null;
    }
}
