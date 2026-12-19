<?php

namespace App\Modules\SeoManager\Services;

use App\Modules\SeoManager\Models\SeoExtJob;
use App\Modules\SeoManager\Models\SeoResearch;
use App\Modules\SeoManager\Models\SeoSetting;
use App\Modules\SeoManager\Models\SeoSite;
use App\Modules\SeoManager\Models\SeoUbCapture;
use App\Modules\SeoManager\Models\SeoUbItem;
use App\Modules\SeoManager\Support\UbError;
use Carbon\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Sleep;

/**
 * Asks Ubersuggest for the queued look-ups (seo_ext_jobs) over its official connection
 * (UbConnect) and keeps the answers (Ubersuggest::keep). seo:work runs it every minute, and a
 * research started by hand runs it right away; one worker per admin at a time.
 *
 * What Ubersuggest does not have for the Philippines (a young site) is asked for the whole
 * world. Backlink reports are made when first asked for: they are asked again until they are
 * ready. "Nothing on this site yet" is an answer, not a failure.
 */
final class UbLookups
{
    const TRIES = 12;             // asks at most while Ubersuggest prepares a report (about six minutes)
    const TRIES_DOWN = 8;         // and while it is down (about three quarters of an hour)
    const COMPETITORS = 5;        // link-building: compared with at most this many competitors

    private int $loc;
    private string $lang;

    public function __construct(private int $userId, private UbConnect $ub)
    {
        $this->loc = (int) config('seo.ubersuggest.location', 2608);
        $this->lang = (string) config('seo.ubersuggest.language', 'en');
    }

    /** Everyone with a connection and look-ups waiting (seo:work). */
    public static function work(int $seconds = 100): int
    {
        if (!Schema::hasColumn('seo_settings', 'ubAuth')) {
            return 0;
        }
        $n = 0;
        foreach (SeoSetting::active()->whereNotNull('ubAuth')->pluck('usersId') as $userId) {
            $n += self::run((int) $userId, $seconds);
        }

        return $n;
    }

    /** Ask for the admin's waiting look-ups, for about $seconds. Returns how many were answered. */
    public static function run(int $userId, int $seconds = 100): int
    {
        $ub = UbConnect::for($userId);
        if (!$ub->connected()) {
            return 0;
        }
        $lock = Cache::lock('seo-ub-lookups-' . $userId, $seconds + 200);
        if (!$lock->get()) {
            return 0;
        }
        try {
            return (new self($userId, $ub))->go($seconds);
        } finally {
            $lock->release();
        }
    }

    private function go(int $seconds): int
    {
        // only the holder of the lock asks: what is still "asking" was left by a worker that died
        SeoExtJob::forUser($this->userId)->where('status', SeoExtJob::SENT)->where('sentAt', '<', Carbon::now()->subMinutes(5))
            ->update(['status' => SeoExtJob::QUEUED, 'updated_at' => Carbon::now()]);
        $end = Carbon::now()->addSeconds($seconds);
        $n = 0;
        $down = 0;
        for ($turn = 0; $turn < 300 && Carbon::now()->lt($end); $turn++) {
            $waiting = SeoExtJob::forUser($this->userId)->where('status', SeoExtJob::QUEUED);
            $job = (clone $waiting)->where(fn ($q) => $q->whereNull('nextAt')->orWhere('nextAt', '<=', Carbon::now()))->orderBy('id')->first();
            if (!$job) {
                $next = (clone $waiting)->min('nextAt');
                if (!$next || Carbon::parse($next)->gte($end)) {
                    break;
                }
                Sleep::for(max(1, min(10, (int) ceil(Carbon::now()->diffInSeconds(Carbon::parse($next), false)))))->seconds();
                continue;
            }
            $job->update(['status' => SeoExtJob::SENT, 'sentAt' => Carbon::now(), 'tries' => min(250, $job->tries + 1)]);
            try {
                $note = $this->ask($job);
                $job->update(['status' => SeoExtJob::DONE, 'doneAt' => Carbon::now(), 'error' => $note,
                    'captured' => (int) SeoUbCapture::where('jobId', $job->id)->sum('rows')]);
                $n++;
                $down = 0;
            } catch (UbError $e) {
                if ($e->kind === UbError::SIGNED_OUT) {
                    $job->update(['status' => SeoExtJob::QUEUED]);   // it waits for the admin to connect again

                    return $n;
                }
                $wait = match (true) {
                    $e->kind === UbError::PREPARING && $job->tries < self::TRIES => min(60, 6 * $job->tries),
                    $e->kind === UbError::OFFLINE && $job->tries < self::TRIES_DOWN => min(900, 15 * 2 ** $job->tries),
                    default => null,
                };
                $job->update($wait !== null
                    ? ['status' => SeoExtJob::QUEUED, 'nextAt' => Carbon::now()->addSeconds($wait)]
                    : ['status' => SeoExtJob::FAILED, 'doneAt' => Carbon::now(), 'error' => mb_substr($e->getMessage(), 0, 300)]);
                if ($e->kind === UbError::OFFLINE && ++$down >= 3) {
                    return $n;   // Ubersuggest is down: seo:work asks again in a minute
                }
            } catch (\Throwable $e) {
                Log::error('SEO look-up failed', ['job' => $job->id, 'kind' => $job->kind, 'error' => $e->getMessage()]);
                $job->update(['status' => SeoExtJob::FAILED, 'doneAt' => Carbon::now(), 'error' => 'DS AXIS could not read the answer.']);
            }
            // the competitors are in: their pages and keywords are looked up next, in this same run
            if ($job->researchId && ($r = SeoResearch::find($job->researchId))) {
                UbResearch::tick($r);
            }
        }

        return $n;
    }

    // ------------------------------------------------------------------ the look-ups

    /** Ask for one look-up and keep what comes. Returns a note for the admin when there was nothing. */
    private function ask(SeoExtJob $job): ?string
    {
        $q = (string) $job->query;
        $none = 'Ubersuggest has nothing on this yet.';

        switch ($job->kind) {
            case 'domain_overview':
                [$d, $where] = $this->here('domain_overview', ['domain' => $q], fn ($a) => isset($a['domain']) || isset($a['organic']));
                unset($d['organicKeywords']);   // "Keywords it ranks for" has them all
                if (!$d) {
                    $d = $this->ub->call('backlinks_overview', ['domain' => $q]);
                }
                $this->keep($job, 'domain_overview' . $where, $d);

                return $d ? null : $none;

            case 'domain_keywords':
                [$d, $where] = $this->here('domain_keywords', ['domain' => $q, 'limit' => 100], fn ($a) => !empty($a['results']));
                $this->keep($job, 'domain_keywords' . $where, $d);

                return empty($d['results']) ? 'It ranks for nothing Ubersuggest knows of yet.' : null;

            case 'top_pages':
                [$d, $where] = $this->here('domain_top_pages', ['domain' => $q, 'limit' => 50], fn ($a) => !empty($a['topPages']));
                $this->keep($job, 'domain_top_pages' . $where, $d);

                return empty($d['topPages']) ? $none : null;

            case 'competitors':
                $d = $this->competitors($q);
                $this->keep($job, 'competitors', $d);

                return empty($d['results']) ? 'Ubersuggest found no competitors yet. Add some to the site\'s project on Ubersuggest and they are used.' : null;

            case 'backlinks':
                $d = $this->ub->call('backlinks', ['domain' => $q, 'limit' => 100, 'one_per_domain' => true]);
                $this->ready($job, $d);
                $this->keep($job, 'backlinks', $d);

                return empty($d['backlinks']) ? 'No site links to it yet, as far as Ubersuggest knows.' : null;

            case 'backlink_opportunities':
                $them = $this->rivals($job);
                if (!$them) {
                    return 'No competitors to compare with yet.';
                }
                $d = $this->ub->call('backlink_opportunity', [
                    'positive_targets' => array_map(fn ($c) => ['target' => $c, 'scope' => 'domain'], $them),
                    'negative_targets' => [['target' => $q, 'scope' => 'domain']], 'limit' => 100,
                ]);
                $this->ready($job, $d);
                $this->keep($job, 'backlink_opportunity', $d);

                return empty($d['backlinks']) ? $none : null;

            case 'keyword_ideas':
                $d = $this->ub->call('match_keywords', ['keywords' => [$q], 'language' => $this->lang, 'locId' => $this->loc, 'limit' => 100]);
                $this->keep($job, 'match_keywords', $d);

                return empty($d['suggestions']) ? $none : null;

            case 'keyword_overview':
                $d = $this->ub->call('keyword_overview', ['keyword' => $q, 'language' => $this->lang, 'locId' => $this->loc]);
                $this->keep($job, 'keyword_overview', $d ? ['results' => [$d]] : []);

                return $d ? null : $none;
        }

        throw new UbError(UbError::REFUSED, 'DS AXIS does not know this look-up.');
    }

    private function keep(SeoExtJob $job, string $tool, array $data): void
    {
        if (!$data) {
            return;
        }
        $site = $job->siteId ? SeoSite::find($job->siteId) : Ubersuggest::siteFor($this->userId, $job->query);
        Ubersuggest::keep($this->userId, $site, $job->kind, (string) $job->query, (string) $job->url, 'ubersuggest:' . $tool, $data, null, $job);
    }

    /** Ask for our country first, then for the whole world when it has nothing there. [answer, " (world)" or ""] */
    private function here(string $tool, array $args, callable $has): array
    {
        $args['language'] = $this->lang;
        $d = $this->ub->call($tool, $args + ['locId' => $this->loc]);
        if ($has($d)) {
            return [$d, ''];
        }
        $d = $this->ub->call($tool, $args);

        return $has($d) ? [$d, ' (world)'] : [[], ''];
    }

    /** A backlink report comes in parts while Ubersuggest makes it: wait for it, then take what there is. */
    private function ready(SeoExtJob $job, array $d): void
    {
        if (!($d['done'] ?? true) && (empty($d['backlinks']) || $job->tries < 4)) {
            throw new UbError(UbError::PREPARING, 'Ubersuggest was still preparing this report.');
        }
    }

    /**
     * The competitors the admin picked in the site's project on Ubersuggest, then the ones
     * Ubersuggest finds by shared keywords. Picked ones are marked: the research prefers them.
     */
    private function competitors(string $host): array
    {
        $args = ['domain' => $host, 'language' => $this->lang, 'locId' => $this->loc];
        $picked = $this->picked($host);
        $rows = [];
        if ($picked) {
            foreach ((array) ($this->report('competitors', $args + ['competitors' => $picked])['results'] ?? []) as $c) {
                $rows[] = (array) $c + ['picked' => true];
            }
        }
        $have = array_flip(array_map(fn ($c) => SeoSite::hostOf((string) ($c['domain'] ?? '')), $rows));
        foreach ((array) ($this->report('competitors', $args + ['limit' => 20])['results'] ?? []) as $c) {
            if (is_array($c) && !isset($have[SeoSite::hostOf((string) ($c['domain'] ?? ''))])) {
                $rows[] = $c;
            }
        }

        return $rows ? ['results' => $rows] : [];
    }

    private function report(string $tool, array $args): array
    {
        $d = $this->ub->call($tool, $args);
        if (!empty($d['pendingData'])) {
            throw new UbError(UbError::PREPARING, 'Ubersuggest was still preparing this report.');
        }

        return $d;
    }

    /** The competitors in the site's own project on Ubersuggest (reading it is free); none is fine. */
    private function picked(string $host): array
    {
        try {
            foreach ((array) data_get($this->ub->call('user_limits'), 'usage.projects', []) as $p) {
                if (is_array($p) && !empty($p['id']) && SeoSite::hostOf((string) ($p['domain'] ?? '')) === $host) {
                    $them = (array) data_get($this->ub->call('get_project', ['project_id' => (string) $p['id']]), 'project.competitors', []);

                    return array_slice(array_values(array_filter(array_map(fn ($d) => SeoSite::hostOf((string) $d), array_keys($them)), fn ($d) => str_contains($d, '.'))), 0, 10);
                }
            }
        } catch (UbError $e) {
            if ($e->kind === UbError::SIGNED_OUT) {
                throw $e;
            }
        }

        return [];
    }

    /** Who to compare the site's links with: the research's competitors, else the last ones known. */
    private function rivals(SeoExtJob $job): array
    {
        $r = $job->researchId ? SeoResearch::find($job->researchId) : null;
        $them = (array) ($r->plan['competitors'] ?? []);
        if (!$them) {
            $q = SeoUbItem::forUser($this->userId)->where('kind', 'competitor')->where('query', $job->query);
            if (!(clone $q)->exists()) {
                $d = $this->competitors((string) $job->query);
                if ($d) {
                    $site = $job->siteId ? SeoSite::find($job->siteId) : Ubersuggest::siteFor($this->userId, $job->query);
                    Ubersuggest::keep($this->userId, $site, 'competitors', (string) $job->query, (string) $job->url, 'ubersuggest:competitors', $d);
                }
            }
            $them = UbResearch::closest($q->get(), (string) $job->query, self::COMPETITORS);
        }

        return array_slice($them, 0, self::COMPETITORS);
    }
}
