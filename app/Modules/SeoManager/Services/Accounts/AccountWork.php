<?php

namespace App\Modules\SeoManager\Services\Accounts;

use App\Modules\SeoManager\Models\SeoAccountChange;
use App\Modules\SeoManager\Models\SeoKeyword;
use App\Modules\SeoManager\Models\SeoPlanBatch;
use App\Modules\SeoManager\Models\SeoPlanItem;
use App\Modules\SeoManager\Models\SeoSetting;
use App\Modules\SeoManager\Models\SeoSite;
use App\Modules\SeoManager\Services\Desktop\DesktopApp;
use App\Modules\SeoManager\Services\Google;
use App\Modules\SeoManager\Services\Growth\GrowthContext;
use App\Modules\SeoManager\Services\Plans\PlanOwn;
use App\Modules\SeoManager\Services\Plans\Plans;
use App\Modules\SeoManager\Services\SeoAi;
use App\Modules\SeoManager\Services\UbConnect;
use App\Modules\SeoManager\Support\GoogleAuth;
use App\Modules\SeoManager\Support\UbError;
use Carbon\Carbon;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use RuntimeException;

/**
 * Things to do in the action plan that are settings in the admin's accounts, not on the website: done by
 * DS AXIS itself, through the official connections, on its server (the computer can be off):
 *  - Google Analytics (GaAdmin): key events, data retention, enhanced measurement, new events from
 *    other events, custom dimensions;
 *  - the tracked keywords (Tracked): DS AXIS's own list and the site's Ubersuggest project.
 * Claude reads the thing, the admin's note for the AI and what the accounts look like now, and picks
 * from that fixed list of changes; nothing else can be done. Each change is read back, kept with what
 * was there before (seo_account_changes) and can be undone. What Google keeps to its own screens
 * (internal traffic, unwanted referrals, cross-domain, the Search Console link) becomes steps for the
 * admin, with a button to the right screen.
 * The looking a thing asks for is done too, read only (LOOKS): Google Analytics reports (ga_look, from
 * a fixed list of dimensions and metrics) and whether the Google tag is in the site's pages
 * (site_tag_check, only that website's pages); a second Claude pass (REPORT) writes what they show and
 * what is still left for the admin. The robot visits it shows are left out of DS AXIS's own numbers
 * (LeaveOut, with Undo) and the admin gets the steps for Google's own filter with the same conditions;
 * the admin's internet address is put into a step by DS AXIS (OwnerIp), never sent to Claude; a step
 * that only checks what the looks show already is dropped (2026-12-22, the user: "can't ai do this").
 *
 * When: every minute (seo:work) for the batches switched "Ready to be fixed", and at once when the admin
 * presses the button on a thing. The desktop app leaves these things alone (holds()); one that turns out
 * to be work on the website (not_mine) goes back to it, and when the desktop app then says it is a
 * setting in the accounts after all (not_possible, later), DS AXIS takes it once more with what the app
 * said, so it never stops between the two (2026-12-22: "purchase" as the key event).
 *
 * Nothing for "your developer" (2026-12-24, the user: "why can't ds axis do it if ds axis can code locally using
 * our .exe? or manage using our extensions? we want as much as possible less friction and ai managing and
 * upgrading the website SEO continuously"): a part of a thing that is work on the website itself (a page that
 * gives an error, a redirect, the Google tag missing on a page or set up wrong) is never a step for the admin:
 * both Claude passes give it as "website", and it becomes a thing of its own in the same batch for the desktop
 * app (handOver, writtenBy 'axis'), which changes the site's code. The second pass (REPORT) can also make the
 * changes the looks show are needed (its own ops, e.g. enhanced measurement's page changes) instead of writing
 * them as steps, and the tracked keywords see DS AXIS's own Ubersuggest research (never "copy the keywords from
 * your research"). What is left for the admin is only what Google keeps to its own screens and what only a
 * person can do.
 */
final class AccountWork
{
    const WHO = 'DS AXIS';
    /** seo_plan_items.writtenBy of the website work DS AXIS gives the desktop app (handOver). */
    const BY = 'axis';
    const MAX_WEBSITE = 4;
    const MAX_TRIES = 3;
    const RETRY_MINUTES = 30;
    const STUCK_MINUTES = 15;
    const MAX_OPS = 12;
    const OPS = ['ga_key_event_add', 'ga_key_event_remove', 'ga_retention_14_months', 'ga_enhanced_on', 'ga_event_rule_add', 'ga_custom_dimension_add', 'kw_track_add', 'kw_track_remove', 'ga_look', 'site_tag_check'];
    /** Read only: nothing changes, nothing to undo. */
    const LOOKS = ['ga_look', 'site_tag_check'];
    const MAX_LOOKS = 5;
    const LOOK_DIMS = ['landingPage', 'landingPagePlusQueryString', 'pagePath', 'sessionDefaultChannelGroup', 'sessionSource', 'sessionMedium', 'sessionSourceMedium', 'country', 'city',
        'deviceCategory', 'browser', 'operatingSystem', 'screenResolution', 'hostName', 'eventName', 'newVsReturning', 'date', 'hour'];
    const LOOK_METRICS = ['sessions', 'totalUsers', 'newUsers', 'engagedSessions', 'engagementRate', 'averageSessionDuration', 'userEngagementDuration', 'screenPageViews', 'eventCount', 'keyEvents', 'bounceRate'];
    const LOOK_MATCH = ['equals' => 'EXACT', 'contains' => 'CONTAINS', 'starts_with' => 'BEGINS_WITH'];
    const LOOK_DAYS = ['7', '28', '90'];
    /** States in which the desktop app leaves a thing alone. */
    const HELD = ['asked', 'working', 'done', 'person', 'failed', 'undone'];
    const GA_WORDS = '/google analytics|analytics (?:property|account|settings?)|key events?|conversion events?|mark .{1,60} as (?:a |an )?(?:goal|conversion|key event)|data retention|enhanced measurement|internal traffic|data streams?|custom dimensions?|event create rules?|google signals/i';
    const KW_WORDS = '/track(?:ed|ing)?\s+(?:key ?words?|search(?:es)?|phrases?|terms?)|key ?words?\s+(?:we|you|ds axis)\s+tracks?|rank\s*tracking|(?:to|from|into|in|off)\s+(?:the\s+)?(?:rank\s+)?tracking\b|tracked list/i';
    const UB_HOME = 'https://app.neilpatel.com/en/dashboard';

    private static ?bool $ready = null;
    private static array $ai = [];

    public static function ready(): bool
    {
        return self::$ready ??= Schema::hasTable('seo_account_changes') && Schema::hasColumn('seo_plan_items', 'acctState');
    }

    public static function forget(): void
    {
        self::$ready = null;
        self::$ai = [];
    }

    /** What a thing is about in the admin's accounts: 'ga', 'keywords' (none = it is website work). */
    public static function about(SeoPlanItem $i): array
    {
        if (in_array($i->checkRule['type'] ?? '', DesktopApp::PERSON_CHECKS, true)) {
            return [];   // connecting a service (giving DS AXIS access) is the admin's
        }
        if ($i->writtenBy === self::BY) {
            return [];   // website work DS AXIS gave the desktop app (handOver)
        }
        $text = implode(' ', array_filter([$i->title, $i->what, $i->why, $i->aiNote, $i->agentState === 'not_possible' ? $i->agentNote : null]));
        $out = [];
        if (preg_match(self::GA_WORDS, $text) || preg_match('/\bGA4?\b/', $text)) {
            $out[] = 'ga';
        }
        if (preg_match(self::KW_WORDS, $text)) {
            $out[] = 'keywords';
        }

        return $out;
    }

    /** Does the admin have what it takes (Claude)? */
    public static function canAsk(int $userId): bool
    {
        return self::$ai[$userId] ??= (new SeoAi(SeoSetting::for($userId)))->ready();
    }

    /** The desktop app leaves this one to DS AXIS. */
    public static function holds(SeoPlanItem $i): bool
    {
        if (!self::ready()) {
            return false;
        }
        if (in_array($i->acctState, self::HELD, true)) {
            return true;
        }

        return $i->acctState === null && self::about($i) && self::canAsk((int) $i->usersId);
    }

    /** May the button show on it? */
    public static function offers(SeoPlanItem $i): bool
    {
        return self::ready() && $i->status === SeoPlanItem::TODO && !in_array($i->acctState, ['asked', 'working'], true) && (bool) self::about($i);
    }

    /** "Do it" / "Try again": the next minute's work, or at once after the answer. */
    public static function ask(SeoPlanItem $i): void
    {
        $i->update(['acctState' => 'asked', 'acctAt' => Carbon::now(), 'acctTries' => 0]);
    }

    /** Written again by the admin: what DS AXIS said about it before does not count. */
    public static function reset(SeoPlanItem $i): void
    {
        if (self::ready() && !in_array($i->acctState, ['done', 'undone'], true)) {
            $i->update(['acctState' => null, 'acctNote' => null, 'acctSteps' => null, 'acctAt' => null, 'acctTries' => 0]);
        }
    }

    // ------------------------------------------------------------------ the work

    /** seo:work: what is due. Returns how many were done. */
    public static function work(int $max = 3, int $seconds = 100, ?int $userId = null): int
    {
        if (!self::ready()) {
            return 0;
        }
        $end = microtime(true) + $seconds;
        $n = 0;
        foreach (self::due($userId) as $i) {
            if ($n >= $max || microtime(true) > $end) {
                break;
            }
            if ($mine = self::claim($i)) {
                self::run($mine);
                $n++;
            }
        }

        return $n;
    }

    private static function due(?int $userId)
    {
        $now = Carbon::now();
        $open = SeoPlanBatch::active()->where('status', SeoPlanBatch::OPEN)->when($userId, fn ($q) => $q->forUser($userId));
        $ready = (clone $open)->where('readyToFix', true)->pluck('id')->all() ?: [0];

        return SeoPlanItem::active()->where('status', SeoPlanItem::TODO)->whereIn('batchId', $open->pluck('id')->all() ?: [0])
            ->where(function ($q) use ($ready, $now) {
                $q->where('acctState', 'asked')
                    ->orWhere(fn ($w) => $w->whereNull('acctState')->whereIn('batchId', $ready))
                    // gave it to the desktop app, which then said it is a setting in the accounts: once more
                    ->orWhere(fn ($w) => $w->where('acctState', 'not_mine')->where('agentState', 'not_possible')->whereColumn('agentAt', '>', 'acctAt')->whereIn('batchId', $ready))
                    ->orWhere(fn ($w) => $w->where('acctState', 'failed')->where('acctTries', '<', self::MAX_TRIES)->where('acctAt', '<', $now->copy()->subMinutes(self::RETRY_MINUTES))->whereIn('batchId', $ready))
                    ->orWhere(fn ($w) => $w->where('acctState', 'working')->where('acctAt', '<', $now->copy()->subMinutes(self::STUCK_MINUTES)));
            })
            ->orderByRaw("CASE WHEN acctState = 'asked' THEN 0 ELSE 1 END")->orderBy('id')->limit(300)->get()
            ->filter(fn (SeoPlanItem $i) => !in_array($i->acctState, [null, 'not_mine'], true) || (self::about($i) && self::canAsk((int) $i->usersId)))->values();
    }

    /** Taken by this worker only (two at once would change things twice). */
    private static function claim(SeoPlanItem $i): ?SeoPlanItem
    {
        $now = Carbon::now();
        $q = SeoPlanItem::where('id', $i->id)->where('status', SeoPlanItem::TODO);
        if ($i->acctState === 'working') {   // a worker that stopped half-way: only one takes it over
            $q->where('acctState', 'working')->where('acctAt', '<', $now->copy()->subMinutes(self::STUCK_MINUTES));
        } elseif ($i->acctState === null) {
            $q->whereNull('acctState');
        } else {
            $q->where('acctState', $i->acctState);
        }
        $took = $q->update(['acctState' => 'working', 'acctAt' => $now]);

        return $took ? $i->fresh() : null;
    }

    public static function run(SeoPlanItem $i): string
    {
        try {
            return self::doItem($i);
        } catch (\Throwable $e) {
            Log::warning('SEO account work failed', ['item' => $i->id, 'error' => $e->getMessage()]);
            $i->update(['acctState' => 'failed', 'acctNote' => mb_substr($e->getMessage(), 0, 2000), 'acctAt' => Carbon::now(), 'acctTries' => (int) $i->acctTries + 1]);
            Plans::forget((int) $i->usersId);

            return 'failed';
        }
    }

    private static function doItem(SeoPlanItem $i): string
    {
        $site = SeoSite::active()->find($i->siteId);
        if (!$site) {
            throw new RuntimeException('Its website is not in SEO Manager any more.');
        }
        $s = SeoSetting::for((int) $i->usersId);
        $ai = new SeoAi($s);
        if (!$ai->ready()) {
            throw new RuntimeException('Add your Claude API key in SEO Manager > Settings first: the AI reads what to change.');
        }
        $about = self::about($i) ?: ['ga', 'keywords'];
        $state = self::state($site, $s, $about);
        $plan = self::decide($ai, $i, $site, $state);
        if (!$plan['ops'] && !$plan['forYou']) {
            $i->update(['acctState' => 'not_mine', 'acctNote' => $plan['why'] ?: 'Nothing to change in your accounts: this is work on the website.', 'acctSteps' => null, 'acctAt' => Carbon::now()]);
            Plans::forget((int) $i->usersId);

            return 'not_mine';
        }
        $r = self::apply($i, $site, $state, $plan['ops']);
        $forYou = $plan['forYou'];
        $website = $plan['website'];
        $found = [];
        if ($r['looks']) {   // what DS AXIS read: written up, and the steps without the looking it did
            try {
                $rep = self::report($ai, $i, $site, $plan, $r, $state);
                [$found, $forYou] = [$rep['found'], $rep['forYou']];
                $website = array_merge($website, $rep['website']);
                if ($rep['ops']) {   // what the looks show is needed, made at once (never a step for the admin)
                    if (array_filter($rep['ops'], fn ($o) => str_starts_with($o['op'], 'kw_')) && !isset($state['keywords'])) {
                        $state['keywords'] = self::kwState($site);
                    }
                    self::merge($r, self::apply($i, $site, $state, $rep['ops']));
                }
                if ($rep['leaveOut']) {
                    self::leaveOut($i, $site, $rep['leaveOut'], $r);
                }
            } catch (\Throwable $e) {
                $found = ['DS AXIS looked at ' . implode('; ', array_column($r['looks'], 'label')) . ', but could not write up what it found: ' . mb_substr($e->getMessage(), 0, 200)];
            }
        }
        // the website work: things of their own for the desktop app (never "ask your developer")
        $handed = $website ? self::handOver($i, $site, $website, $found) : [];
        $steps = OwnerIp::fill(self::needed(array_values(array_unique(array_merge($r['left'], $forYou)))), (int) $i->usersId);
        $lines = array_merge($r['done'], $r['skipped'] ? ['Already so: ' . implode('; ', $r['skipped'])] : [], $r['notes'], $r['failed'],
            $handed ? ['The desktop app does the work on the website, as ' . (count($handed) === 1 ? 'a thing' : 'things') . ' of its own in this batch: ' . implode('; ', array_column($handed, 'title'))] : []);
        $note = mb_substr(implode("\n", $lines) ?: ($r['looks'] ? 'DS AXIS looked at ' . implode('; ', array_column($r['looks'], 'label')) . '.' : $plan['summary']), 0, 4000);
        $open = self::links($about, $state, $r, $steps);
        $now = Carbon::now();
        if ($r['changed']) {
            SeoPlanBatch::where('id', $i->batchId)->whereNull('startedAt')->update(['startedAt' => $now, 'updated_at' => $now]);   // an analysis does not replace it now
        }
        if ($r['failed']) {
            $i->update(['acctState' => 'failed', 'acctNote' => $note, 'acctSteps' => $steps || $open || $found || $handed ? ['steps' => $steps, 'open' => $open, 'found' => $found, 'website' => $handed] : null, 'acctAt' => $now, 'acctTries' => (int) $i->acctTries + 1]);
            $out = 'failed';
        } elseif ($steps) {
            $i->update(['acctState' => 'person', 'acctNote' => $note, 'acctSteps' => ['steps' => $steps, 'open' => $open, 'found' => $found, 'website' => $handed], 'acctAt' => $now]);
            $out = 'person';
        } else {
            $gave = $handed ? ' The desktop app does the work on the website: ' . implode('; ', array_column($handed, 'title')) . '.' : '';
            Plans::done($i, self::WHO, null, mb_substr('Done by DS AXIS in your accounts. ' . implode(' ', $r['done'] ?: ($r['skipped'] ?: $found)) . $gave, 0, 1000));
            $i->update(['acctState' => 'done', 'acctNote' => $note, 'acctSteps' => $found || $handed ? ['steps' => [], 'open' => [], 'found' => $found, 'website' => $handed] : null, 'acctAt' => $now]);
            $out = 'done';
        }
        Plans::forget((int) $i->usersId);

        return $out;
    }

    // ------------------------------------------------------------------ what the accounts look like now

    private static function state(SeoSite $site, SeoSetting $s, array $about): array
    {
        $out = [];
        if (in_array('ga', $about, true)) {
            $out['ga'] = self::gaState($site, $s);
        }
        if (in_array('keywords', $about, true)) {
            $out['keywords'] = self::kwState($site);
        }

        return $out;
    }

    private static function gaState(SeoSite $site, SeoSetting $s): array
    {
        $pid = GaAdmin::id($site->ga4PropertyId);
        if ($pid === '') {
            return ['connected' => false, 'why' => 'This website has no Google Analytics property in SEO Manager (Sites > the website > GA4 property id).'];
        }
        [$creds] = GoogleAuth::credentials($s);
        if (!$creds) {
            return ['connected' => false, 'why' => 'There is no Google service account key in SEO Manager > Settings.'];
        }
        $ga = new GaAdmin($creds);
        try {
            $p = $ga->property($pid);
            $streams = $ga->streams($pid);
        } catch (GaError $e) {
            return ['connected' => false, 'why' => $e->getMessage(), '_property' => $pid];
        }
        $host = SeoSite::hostOf((string) $site->host);
        $stream = collect($streams)->first(fn ($x) => SeoSite::hostOf((string) data_get($x, 'webStreamData.defaultUri')) === $host) ?: ($streams[0] ?? null);
        $try = function (callable $do) {
            try {
                return $do();
            } catch (\Throwable $e) {
                return ['error' => mb_substr($e->getMessage(), 0, 300)];
            }
        };
        $top = $try(fn () => collect((new Google($creds))->gaReport($pid, '28daysAgo', 'yesterday', ['eventName'], ['eventCount'], 60))
            ->mapWithKeys(fn ($r) => [$r['eventName'] => (int) $r['eventCount']])->all());

        return [
            'connected' => true,
            'property' => $pid,
            'account' => GaAdmin::id((string) ($p['parent'] ?? '')),
            'name' => (string) ($p['displayName'] ?? ''),
            'serviceAccount' => $ga->email(),
            'keyEvents' => $try(fn () => array_map(fn ($k) => ['eventName' => $k['eventName'] ?? '', 'countingMethod' => $k['countingMethod'] ?? 'ONCE_PER_EVENT', 'name' => $k['name'] ?? ''], $ga->keyEvents($pid))),
            'dataRetention' => $try(fn () => (string) ($ga->retention($pid)['eventDataRetention'] ?? '')),
            'streams' => array_map(fn ($x) => ['name' => $x['name'] ?? '', 'displayName' => $x['displayName'] ?? '', 'url' => data_get($x, 'webStreamData.defaultUri'), 'measurementId' => data_get($x, 'webStreamData.measurementId')], $streams),
            'stream' => $stream['name'] ?? null,
            'enhancedMeasurement' => $stream ? $try(fn () => array_intersect_key($ga->enhanced($stream['name']), array_flip(array_merge(['streamEnabled'], array_values(GaAdmin::FEATURES))))) : null,
            'eventCreateRules' => $stream ? $try(fn () => array_map(fn ($x) => ['name' => $x['name'] ?? '', 'destinationEvent' => $x['destinationEvent'] ?? '', 'conditions' => $x['eventConditions'] ?? []], $ga->rules($stream['name']))) : [],
            'customDimensions' => $try(fn () => array_map(fn ($d) => ['parameterName' => $d['parameterName'] ?? '', 'displayName' => $d['displayName'] ?? '', 'scope' => $d['scope'] ?? ''], $ga->dimensions($pid))),
            'topEventsLast28Days' => $top,
            '_ga' => $ga,
        ];
    }

    private static function kwState(SeoSite $site): array
    {
        $rows = SeoKeyword::active()->where('siteId', $site->id)->orderByDesc('impressions')->orderBy('keyword')->limit(400)->get(['keyword', 'position', 'impressions', 'clicks']);
        $out = ['dsAxis' => [
            'count' => SeoKeyword::active()->where('siteId', $site->id)->count(),
            'keywords' => $rows->map(fn ($k) => ['keyword' => $k->keyword, 'position' => $k->position !== null ? round((float) $k->position, 1) : null, 'impressions' => (int) $k->impressions])->all(),
        ]];
        // DS AXIS's own last Ubersuggest research: the keywords a thing asks to add are taken from it, never copied by the admin
        try {
            if ($research = GrowthContext::research($site)) {
                $out['research'] = ['keywordGaps' => $research['keywordGaps'], 'contentPlan' => $research['contentPlan']];
            }
        } catch (\Throwable) {
            // the keywords are still there without it
        }
        $ub = UbConnect::for((int) $site->usersId);
        if (!$ub->connected()) {
            $out['ubersuggest'] = ['connected' => false, 'why' => 'Ubersuggest is not connected in SEO Manager > Settings.'];

            return $out;
        }
        try {
            $p = Tracked::ubProject($ub, $site);
            $out['ubersuggest'] = $p
                ? ['connected' => true, 'project' => $p['domain'], 'limit' => $p['limit'], 'used' => array_sum(array_map('count', $p['keywords'])), 'keywords' => array_keys($p['keywords']), '_project' => $p, '_ub' => $ub]
                : ['connected' => true, 'project' => null, 'why' => 'Ubersuggest has no project for ' . $site->host . '.'];
        } catch (UbError $e) {
            $out['ubersuggest'] = ['connected' => false, 'why' => Tracked::ubSaid($e)];
        }

        return $out;
    }

    /** What Claude reads: the state without the working parts (keys starting with _). */
    private static function shown(array $state): array
    {
        $strip = function ($v) use (&$strip) {
            if (!is_array($v)) {
                return is_object($v) ? null : $v;
            }
            $out = [];
            foreach ($v as $k => $x) {
                if (!(is_string($k) && str_starts_with($k, '_'))) {
                    $out[$k] = $strip($x);
                }
            }

            return $out;
        };

        return $strip($state);
    }

    // ------------------------------------------------------------------ Claude

    const OPS_HELP = <<<'TXT'
- ga_key_event_add (event, counting): count an event as a key event (a goal) in Google Analytics.
- ga_key_event_remove (event): stop counting an event as a key event.
- ga_retention_14_months: keep Google Analytics' event data 14 months instead of 2.
- ga_enhanced_on (features): turn on enhanced measurement features of the website's data stream: scrolls, outbound_clicks, site_search, video_engagement, file_downloads, page_changes, form_interactions (form_interactions makes the form_start and form_submit events).
- ga_event_rule_add (event, conditions): a new event made from another event when its conditions match, e.g. sign_up when event_name equals page_view and page_location contains /thank-you. The first condition is event_name.
- ga_custom_dimension_add (param, name, scope): report an event parameter as a custom dimension.
- kw_track_add (keywords): track search phrases for the site, in DS AXIS's list and, when it is connected, in the site's Ubersuggest project.
- kw_track_remove (keywords): stop tracking search phrases, in both.
TXT;

    const SYSTEM = <<<'TXT'
You help the owner of a small Philippine company with one thing to do from their website's SEO action plan. DS AXIS can change some settings in the owner's accounts itself, through the official connections, with exactly these operations and no others:
TXT . "\n" . self::OPS_HELP . "\n" . <<<'TXT'
It can also look, read only (nothing changes), at most 5 looks:
- ga_look (label, dimensions, metrics, filter, days): a Google Analytics report of the last 7, 28 or 90 days, up to 3 dimensions and 5 metrics from the lists the schema allows, the 25 biggest rows, optionally only rows whose filter field equals / contains / starts with a value (e.g. sessionDefaultChannelGroup equals Direct). '(not set)' is a value like any other. label: what it is for, in a few words.
- site_tag_check (label, urls): opens up to 5 pages of this website (full addresses or paths like /blog/x) and says whether the Google tag with the stream's measurement id is in them.

Decide what to do for this one thing:
- Do only what the thing asks. The owner's note for the AI, when there is one, comes first and wins over the thing's text.
- Use the accounts as they are now (given below): exact event names (topEventsLast28Days, keyEvents), keywords exactly as tracked. Leave out an operation that would change nothing.
- Keywords a thing asks to add from the research (easier keywords, gaps, near-wins) are in accounts.keywords.research: take them from there with kw_track_add. Never send the owner to copy keywords from their research.
- When the thing asks to look at reports or pages (find odd or robot visits, check a page, check that the tag loads, compare sources, countries or devices), do that looking yourself with ga_look and site_tag_check instead of steps for the owner; after the looks you write up what they show. Never give the owner a step that only opens a report or a page to look at it.
- website: the parts of the thing that are work on the website itself, when the thing also has work in the accounts: a page that gives an error or should redirect, the Google tag missing on pages or set up wrong (for example send_page_view false), code that sends an event, a setting in the site's code. Each becomes a thing of its own for the desktop app, which changes the website's code and puts it live: title (what to do, starting with a verb, under 90 characters), what (the exact change with its values: page addresses, the measurement id, event names), page (the page's full address or path, else empty). Never put website work into forYou, and never tell the owner to ask a developer.
- What the thing asks that none of the operations and no website work can do goes into forYou: short steps the owner follows, with the exact values to type and where to click. Only what a person has to do themselves belongs there. Google keeps these to its own screens: internal traffic (Admin > Data streams > the stream > Configure tag settings > Show more > Define internal traffic, then Admin > Data filters), data filters, unwanted referrals, cross-domain measurement, the Search Console link (Admin > Product links > Search Console links). In Ubersuggest only the tracked keywords can be changed.
- Robot, spam or broken visits: look for them with ga_look (for example country, browser, deviceCategory or operatingSystem with sessions, engagedSessions and averageSessionDuration, or the Direct visits only). After the looks DS AXIS leaves the robot groups out of its own numbers and writes the owner the steps for Google's own filter itself, so plan no steps for them.
- Internal traffic (the owner's own team's visits) only when the thing or the owner's note asks for it. Where the owner's internet address goes, write OWNER_IP exactly: DS AXIS puts in the address the owner uses DS AXIS from. Never send the owner to look their address up.
- When the thing is only about the website itself (its code, its pages, putting the Google tag on pages), with nothing to change or look at in the accounts: handles none, no ops, no forYou, no website, and why says so; the desktop app does the whole thing.
- desktopAppSaid, when given: the desktop app (it changes the website's code) tried this thing and could not, saying why. Do the part in the accounts it names with the operations (e.g. ga_key_event_add when it says an event has to be a key event), and put what is left for a person (e.g. a setting on the website's server) into forYou; do not answer handles none then.
- When an account cannot be read (connected false), still list the operations the thing needs: DS AXIS tells the owner why they could not be done.
- Fields an operation does not use: empty string or empty list; counting once_per_event; scope event; days 28; filter field empty.
- summary: one or two plain sentences on what DS AXIS changes. why: one sentence when handles is part or none. Write simply, for someone who is not an SEO expert.
TXT;

    private static function decide(SeoAi $ai, SeoPlanItem $i, SeoSite $site, array $state): array
    {
        $in = [
            'website' => ['name' => $site->name, 'url' => $site->url],
            'thing' => array_filter(['title' => $i->title, 'what' => $i->what, 'why' => $i->why, 'page' => $i->url, 'search' => $i->keyword]),
            'ownerNoteForTheAi' => $i->aiNote ?: null,
            'desktopAppSaid' => $i->agentState === 'not_possible' ? $i->agentNote : null,
            'accounts' => self::shown($state),
        ];
        $in['robotVisitsDsAxisLeavesOutAlready'] = array_map([LeaveOut::class, 'label'], LeaveOut::groups($site));
        $a = $ai->json(self::SYSTEM, json_encode($in, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), self::schema(), 4000, 'medium', 90);

        return self::normalize($a);
    }

    public static function schema(): array
    {
        $str = ['type' => 'string'];
        $obj = fn (array $props) => ['type' => 'object', 'properties' => $props, 'required' => array_keys($props), 'additionalProperties' => false];
        $list = fn (array $item) => ['type' => 'array', 'items' => $item];

        return $obj([
            'handles' => ['type' => 'string', 'enum' => ['all', 'part', 'none']],
            'ops' => $list($obj([
                'op' => ['type' => 'string', 'enum' => self::OPS],
                'event' => $str,
                'counting' => ['type' => 'string', 'enum' => ['once_per_event', 'once_per_session']],
                'features' => $list(['type' => 'string', 'enum' => array_keys(GaAdmin::FEATURES)]),
                'conditions' => $list($obj(['field' => $str, 'match' => ['type' => 'string', 'enum' => array_keys(GaAdmin::MATCH)], 'value' => $str])),
                'param' => $str,
                'name' => $str,
                'scope' => ['type' => 'string', 'enum' => ['event', 'user']],
                'keywords' => $list($str),
                'label' => $str,
                'dimensions' => $list(['type' => 'string', 'enum' => self::LOOK_DIMS]),
                'metrics' => $list(['type' => 'string', 'enum' => self::LOOK_METRICS]),
                'filter' => $obj(['field' => ['type' => 'string', 'enum' => array_merge([''], self::LOOK_DIMS)], 'match' => ['type' => 'string', 'enum' => array_keys(self::LOOK_MATCH)], 'value' => $str]),
                'days' => ['type' => 'string', 'enum' => self::LOOK_DAYS],
                'urls' => $list($str),
            ])),
            'forYou' => $list($str),
            'website' => $list(self::websiteSchema()),
            'summary' => $str,
            'why' => $str,
        ]);
    }

    /** One piece of website work for the desktop app. */
    private static function websiteSchema(): array
    {
        $str = ['type' => 'string'];

        return ['type' => 'object', 'additionalProperties' => false, 'required' => ['title', 'what', 'page'], 'properties' => ['title' => $str, 'what' => $str, 'page' => $str]];
    }

    /** @return array<int, array{title: string, what: string, page: string}> */
    private static function cleanWebsite($list): array
    {
        $out = [];
        foreach (array_filter((array) $list, 'is_array') as $w) {
            $title = trim(preg_replace('/\s+/', ' ', (string) ($w['title'] ?? '')));
            if ($title === '') {
                continue;
            }
            $out[] = ['title' => mb_substr($title, 0, 160), 'what' => mb_substr(trim((string) ($w['what'] ?? '')), 0, 3000), 'page' => mb_substr(trim((string) ($w['page'] ?? '')), 0, 500)];
        }

        return array_slice($out, 0, self::MAX_WEBSITE);
    }

    private static function normalize(array $a): array
    {
        $ops = [];
        foreach (array_slice(array_values(array_filter((array) ($a['ops'] ?? []), 'is_array')), 0, self::MAX_OPS) as $o) {
            if (in_array($o['op'] ?? '', self::OPS, true)) {
                $ops[] = $o;
            }
        }

        return [
            'handles' => in_array($a['handles'] ?? '', ['all', 'part', 'none'], true) ? $a['handles'] : 'none',
            'ops' => $ops,
            'forYou' => array_slice(array_values(array_filter(array_map(fn ($x) => mb_substr(trim((string) $x), 0, 600), (array) ($a['forYou'] ?? [])))), 0, 12),
            'website' => self::cleanWebsite($a['website'] ?? []),
            'summary' => mb_substr(trim((string) ($a['summary'] ?? '')), 0, 600),
            'why' => mb_substr(trim((string) ($a['why'] ?? '')), 0, 600),
        ];
    }

    // ------------------------------------------------------------------ doing it

    /** @return array{done: string[], skipped: string[], failed: string[], notes: string[], left: string[], changed: int} */
    private static function apply(SeoPlanItem $i, SeoSite $site, array &$state, array $ops): array
    {
        $r = ['done' => [], 'skipped' => [], 'failed' => [], 'notes' => [], 'left' => [], 'changed' => 0, 'looks' => []];
        $log = function (string $service, string $op, ?string $target, string $label, $before, $after) use ($i, $site, &$r) {
            SeoAccountChange::create(['usersId' => $i->usersId, 'siteId' => $site->id, 'itemId' => $i->id, 'service' => $service, 'op' => $op, 'target' => $target ? mb_substr($target, 0, 255) : null,
                'label' => mb_substr($label, 0, 255), 'before' => $before, 'after' => $after, 'appliedBy' => self::WHO, 'appliedAt' => Carbon::now(), 'delete_status' => 'active']);
            $r['done'][] = $label;
            $r['changed']++;
        };
        $ga = $state['ga'] ?? null;
        $kwAdd = [];
        $kwRemove = [];
        $looks = array_slice(array_values(array_filter($ops, fn ($o) => in_array($o['op'], self::LOOKS, true))), 0, self::MAX_LOOKS);
        $ops = array_values(array_filter($ops, fn ($o) => !in_array($o['op'], self::LOOKS, true)));
        foreach ($looks as $o) {
            $r['looks'][] = self::look($site, $ga, $o);
        }
        foreach ($ops as $o) {
            if (str_starts_with($o['op'], 'kw_')) {
                $o['op'] === 'kw_track_add' ? array_push($kwAdd, ...(array) ($o['keywords'] ?? [])) : array_push($kwRemove, ...(array) ($o['keywords'] ?? []));
                continue;
            }
            if (!$ga || empty($ga['connected'])) {
                $r['failed'][] = $ga['why'] ?? 'Google Analytics could not be read.';
                break;
            }
            try {
                self::gaOp($ga, $o, $r, $log);
            } catch (GaError $e) {
                $r['failed'][] = $e->getMessage();
                if (in_array($e->kind, [GaError::OFF, GaError::ROLE], true)) {
                    break;   // the next ones would be refused the same way
                }
            } catch (RuntimeException $e) {
                $r['failed'][] = $e->getMessage();
            }
        }
        if ($kwAdd || $kwRemove) {
            self::kwOps($site, $state['keywords'] ?? self::kwState($site), Tracked::clean($kwAdd), Tracked::clean($kwRemove), $r, $log);
            unset($state['keywords']);   // read again by a second pass that changes them too
        }
        if ($ga !== null) {
            $state['ga'] = $ga;   // the accounts as they are now (a second pass starts from them)
        }

        return $r;
    }

    /** A second pass's result added to the first one's. */
    private static function merge(array &$r, array $more): void
    {
        foreach (['done', 'skipped', 'failed', 'notes', 'left'] as $k) {
            array_push($r[$k], ...$more[$k]);
        }
        $r['changed'] += $more['changed'];
    }

    /**
     * The website work Claude found: each a thing of its own in the same batch, for the desktop app (it changes
     * the site's code). One with the same title in the batch is not made twice (Try again).
     *
     * @return array<int, array{id: int, title: string}>
     */
    private static function handOver(SeoPlanItem $i, SeoSite $site, array $parts, array $found): array
    {
        $batch = SeoPlanBatch::active()->where('status', SeoPlanBatch::OPEN)->find($i->batchId);
        if (!$batch || !PlanOwn::ready()) {
            return [];
        }
        $out = [];
        foreach ($parts as $p) {
            $url = self::pageOf($site, $p['page']);
            if ($p['page'] !== '' && $url === null) {
                continue;   // a page of another website: not this site's work
            }
            $title = mb_substr($p['title'], 0, 255);
            $have = SeoPlanItem::active()->where('batchId', $batch->id)->where('siteId', $site->id)->whereRaw('LOWER(title) = ?', [mb_strtolower($title)])->first();
            if ($have) {
                $out[] = ['id' => (int) $have->id, 'title' => (string) $have->title];
                continue;
            }
            try {
                $n = PlanOwn::add($site, $batch, ['title' => $title, 'what' => $p['what'] ?: $title, 'url' => $url, 'keyword' => null,
                    'group' => 'technical', 'impact' => isset(SeoPlanItem::IMPACT[$i->impact]) ? $i->impact : 'medium'], self::WHO);
            } catch (\Throwable $e) {
                Log::warning('SEO website work not added', ['item' => $i->id, 'error' => $e->getMessage()]);
                continue;
            }
            $why = 'DS AXIS found this while doing "' . $i->title . '"' . ($found ? ': ' . implode(' ', array_slice($found, 0, 3)) : '.');
            $n->update(['writtenBy' => self::BY, 'why' => mb_substr($why, 0, 2000)]);
            $out[] = ['id' => (int) $n->id, 'title' => (string) $n->title];
        }

        return $out;
    }

    /** A page of this website as a full address (a path is put on the site's own address), else null. */
    private static function pageOf(SeoSite $site, string $page): ?string
    {
        $page = trim($page);
        if ($page === '') {
            return null;
        }
        $url = str_starts_with($page, '/') ? rtrim((string) $site->url, '/') . $page : $page;

        return preg_match('#^https?://#i', $url) && SeoSite::hostOf($url) === SeoSite::hostOf((string) $site->url) ? mb_substr($url, 0, 500) : null;
    }

    // ------------------------------------------------------------------ looking (read only)

    /** @return array{label: string, op: string, result?: array, error?: string} */
    private static function look(SeoSite $site, ?array $ga, array $o): array
    {
        $label = mb_substr(trim((string) ($o['label'] ?? '')), 0, 120);
        try {
            if ($o['op'] === 'site_tag_check') {
                return ['label' => $label ?: 'the Google tag on the pages', 'op' => $o['op'], 'result' => self::tagCheck($site, $ga, (array) ($o['urls'] ?? []))];
            }
            if (!$ga || empty($ga['connected'])) {
                throw new RuntimeException($ga['why'] ?? 'Google Analytics could not be read.');
            }
            $dims = array_values(array_unique((array) ($o['dimensions'] ?? [])));
            $mets = array_values(array_unique((array) ($o['metrics'] ?? [])));
            if (array_diff($dims, self::LOOK_DIMS) || array_diff($mets, self::LOOK_METRICS) || !$mets || count($dims) > 3 || count($mets) > 5) {
                throw new RuntimeException('That report is not one DS AXIS asks for (at most 3 dimensions and 1 to 5 metrics from its list).');
            }
            $days = in_array((string) ($o['days'] ?? ''), self::LOOK_DAYS, true) ? (int) $o['days'] : 28;
            $filter = null;
            $f = (array) ($o['filter'] ?? []);
            if (($f['field'] ?? '') !== '') {
                $value = trim((string) ($f['value'] ?? ''));
                if (!in_array($f['field'], self::LOOK_DIMS, true) || !isset(self::LOOK_MATCH[$f['match'] ?? '']) || $value === '' || mb_strlen($value) > 100) {
                    throw new RuntimeException('That report\'s filter is not one DS AXIS asks for.');
                }
                $filter = ['fieldName' => $f['field'], 'stringFilter' => ['matchType' => self::LOOK_MATCH[$f['match']], 'value' => $value]];
            }
            $creds = GoogleAuth::credentials(SeoSetting::for((int) $site->usersId))[0];
            $rows = (new Google($creds))->gaReport((string) $ga['property'], $days . 'daysAgo', 'yesterday', $dims, $mets, 25, ['metric' => ['metricName' => $mets[0]], 'desc' => true], $filter);
            $rows = array_map(fn ($row) => array_map(fn ($v) => is_float($v) ? round($v, 3) : mb_substr((string) $v, 0, 200), $row), $rows);

            return ['label' => $label ?: implode(', ', $dims ?: ['the totals']), 'op' => $o['op'], 'result' => ['days' => $days, 'filter' => $filter ? $f['field'] . ' ' . $f['match'] . ' ' . $filter['stringFilter']['value'] : null, 'rows' => $rows]];
        } catch (\Throwable $e) {
            return ['label' => $label ?: $o['op'], 'op' => $o['op'], 'error' => mb_substr($e->getMessage(), 0, 300)];
        }
    }

    /** Opens up to 5 pages of the site itself (never another address) and looks for the Google tag. */
    private static function tagCheck(SeoSite $site, ?array $ga, array $urls): array
    {
        $mid = null;
        foreach ((array) ($ga['streams'] ?? []) as $x) {
            if (($x['name'] ?? '') === ($ga['stream'] ?? '-')) {
                $mid = $x['measurementId'] ?? null;
            }
        }
        $base = rtrim((string) $site->url, '/');
        $host = SeoSite::hostOf((string) $site->url);
        $out = [];
        foreach (array_slice(array_values(array_unique(array_map(fn ($u) => trim((string) $u), $urls))), 0, 5) as $u) {
            $url = str_starts_with($u, '/') ? $base . $u : $u;
            if (!preg_match('#^https?://#i', $url) || SeoSite::hostOf($url) !== $host) {
                $out[] = ['url' => mb_substr($u, 0, 200), 'result' => 'not a page of ' . $host . ', not opened'];
                continue;
            }
            try {
                $res = Http::timeout(15)->withHeaders(['User-Agent' => 'Mozilla/5.0 (compatible; DS-AXIS-SEO/1.0; tag check)'])->get($url);
            } catch (\Throwable $e) {
                $out[] = ['url' => $url, 'result' => 'did not open: ' . mb_substr($e->getMessage(), 0, 120)];
                continue;
            }
            $html = (string) $res->body();
            preg_match_all('/\bG-[A-Z0-9]{6,12}\b/', $html, $m);
            $ids = array_values(array_unique($m[0]));
            $out[] = ['url' => $url, 'httpStatus' => $res->status(), 'streamMeasurementId' => $mid, 'thatIdInThePage' => $mid ? in_array($mid, $ids, true) : null,
                'otherMeasurementIds' => array_values(array_diff($ids, [$mid])), 'gtagScript' => str_contains($html, 'googletagmanager.com/gtag/js'), 'tagManager' => (bool) preg_match('/\bGTM-[A-Z0-9]{4,}\b/', $html)];
        }

        return $out;
    }

    const REPORT = <<<'TXT'
You planned one thing from a website's SEO action plan for the owner of a small Philippine company, and DS AXIS has done it: the changes below are made, and the looks below are what DS AXIS read in Google Analytics (reports) and on the website's pages. Write for the owner, who is not an SEO expert:
- found: up to 6 short sentences on what the looks show, with the numbers that matter and what they mean (for example which visits look like robots and why, or whether the Google tag is on the pages). Only what the data shows; say plainly when it shows nothing unusual, and when a look could not be read.
- ops: the changes in the owner's accounts that the looks show this thing needs, from this list only (accounts below is how they are now; leave out what is so already). DS AXIS makes them at once, so never write them as steps:
TXT . "\n" . self::OPS_HELP . "\n" . <<<'TXT'
  For example: page views missing on a site whose pages change without loading a new page: ga_enhanced_on with page_changes.
- website: the work on the website itself the looks show is needed (a page that gives an error or should redirect, the Google tag missing on a page or set up wrong, such as send_page_view false). Each becomes a thing of its own for the desktop app, which changes the website's code and puts it live: title (what to do, starting with a verb, under 90 characters), what (the exact change with its values: page addresses, the measurement id), page (the page's full address or path, else empty). Never put website work into forYou, and never tell the owner to ask a developer.
- forYou: only the steps still left for the owner that only a person can do, with the exact values to type and where to click (Google keeps some settings to its own screens, such as internal traffic and data filters). Leave out the looking DS AXIS did already, what ops makes and the website work. Empty when nothing is left.
- Never a step that only checks something the looks show already. Google Analytics counting visits that land on a page means its tag runs on that page (also when it comes through Google Tag Manager), so no Tag Manager Preview or Tag Assistant step for that.
- Internal traffic (the owner's own team's visits) only when the thing or the owner's note asks for it, or the looks show the team's own visits are a real part of the numbers (not one or two visits). Where the owner's internet address goes, write OWNER_IP exactly: DS AXIS puts in the address the owner uses DS AXIS from. Never send the owner to look their address up.
- leaveOut: the groups of visits the looks show are robots or not real people, for DS AXIS to leave out of its own numbers. A clear case only: many visits with no engaged visits and about 0 seconds, from a country, browser, device or operating system where real visitors would engage. Each group is 1 to 3 conditions that must all match, each an exact value as it appears in the looks, on country, region, city, browser, operatingSystem, deviceCategory, screenResolution, sessionSource or sessionMedium. Never a group with real engaged visitors or goal completions in it, never the Philippines, never a browser, device, operating system or medium alone (pair it with a country). why: the numbers that show it, in a few words. DS AXIS writes the owner the steps for Google's own filter with the same conditions, so do not put those steps in forYou. Empty when the looks show no clear robots, and for groups in robotVisitsDsAxisLeavesOutAlready.
Write simply. The owner's note for the AI, when there is one, comes first.
TXT;

    private static function report(SeoAi $ai, SeoPlanItem $i, SeoSite $site, array $plan, array $r, array $state = []): array
    {
        $in = [
            'website' => ['name' => $site->name, 'url' => $site->url],
            'thing' => array_filter(['title' => $i->title, 'what' => $i->what, 'why' => $i->why, 'page' => $i->url]),
            'ownerNoteForTheAi' => $i->aiNote ?: null,
            'changed' => $r['done'], 'alreadySo' => $r['skipped'], 'couldNotDo' => $r['failed'],
            'looks' => $r['looks'],
            'accounts' => self::shown($state),
            'stepsYouPlannedForTheOwner' => $plan['forYou'],
            'websiteWorkYouPlanned' => $plan['website'],
            'robotVisitsDsAxisLeavesOutAlready' => array_map([LeaveOut::class, 'label'], LeaveOut::groups($site)),
        ];
        $str = ['type' => 'string'];
        $group = ['type' => 'object', 'additionalProperties' => false, 'required' => ['conditions', 'why'], 'properties' => [
            'conditions' => ['type' => 'array', 'items' => ['type' => 'object', 'additionalProperties' => false, 'required' => ['dim', 'value'],
                'properties' => ['dim' => ['type' => 'string', 'enum' => array_keys(LeaveOut::DIMS)], 'value' => $str]]],
            'why' => $str,
        ]];
        // the same changes as the first pass, without the looks (nothing more is written up after this pass)
        $op = self::schema()['properties']['ops']['items'];
        $op['properties']['op']['enum'] = array_values(array_diff(self::OPS, self::LOOKS));
        $a = $ai->json(self::REPORT, json_encode($in, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), [
            'type' => 'object', 'additionalProperties' => false, 'required' => ['found', 'ops', 'website', 'forYou', 'leaveOut'],
            'properties' => ['found' => ['type' => 'array', 'items' => $str], 'ops' => ['type' => 'array', 'items' => $op], 'website' => ['type' => 'array', 'items' => self::websiteSchema()],
                'forYou' => ['type' => 'array', 'items' => $str], 'leaveOut' => ['type' => 'array', 'items' => $group]],
        ], 3000, 'medium', 90);
        $clean = fn ($l, int $n) => array_slice(array_values(array_filter(array_map(fn ($x) => mb_substr(trim((string) $x), 0, 600), (array) $l))), 0, $n);
        $ops = array_values(array_filter(self::normalize(['ops' => $a['ops'] ?? []])['ops'], fn ($o) => !in_array($o['op'], self::LOOKS, true)));

        return ['found' => $clean($a['found'] ?? [], 6), 'ops' => $ops, 'website' => self::cleanWebsite($a['website'] ?? []), 'forYou' => $clean($a['forYou'] ?? [], 12),
            'leaveOut' => LeaveOut::clean(array_filter((array) ($a['leaveOut'] ?? []), 'is_array'))];
    }

    /**
     * The robot groups the looks showed: left out of DS AXIS's own numbers from now on (the check and Goals ask
     * Google without them; Undo puts them back), and the steps for Google's own filter, which only its screens make.
     */
    private static function leaveOut(SeoPlanItem $i, SeoSite $site, array $groups, array &$r): void
    {
        if (!LeaveOut::ready()) {
            return;
        }
        [$added, $already] = LeaveOut::add($site, $groups, Carbon::now()->toDateTimeString());
        if ($added) {
            $label = 'DS AXIS leaves these robot visits out of its own numbers now: ' . implode('; ', array_map([LeaveOut::class, 'label'], $added));
            SeoAccountChange::create(['usersId' => $i->usersId, 'siteId' => $site->id, 'itemId' => $i->id, 'service' => 'axis', 'op' => 'ga_leave_out', 'target' => null,
                'label' => mb_substr($label, 0, 255), 'before' => null, 'after' => ['groups' => $added], 'appliedBy' => self::WHO, 'appliedAt' => Carbon::now(), 'delete_status' => 'active']);
            $r['done'][] = $label;
            $r['changed']++;
        }
        if ($already) {
            $r['skipped'][] = 'DS AXIS left out ' . implode('; ', array_map([LeaveOut::class, 'label'], $already)) . ' already';
        }
        array_push($r['left'], ...LeaveOut::googleSteps(array_merge($added, $already)));
    }

    /** Steps that only check what DS AXIS has seen already go (Google Analytics counting visits on a page = its tag runs there). */
    private static function needed(array $steps): array
    {
        return array_values(array_filter($steps, fn ($s) => !preg_match('/tags fired|tag assistant/i', $s)));
    }

    private static function gaOp(array &$ga, array $o, array &$r, callable $log): void
    {
        /** @var GaAdmin $api */
        $api = $ga['_ga'];
        $pid = $ga['property'];
        $event = trim((string) ($o['event'] ?? ''));
        $okName = fn (string $n) => (bool) preg_match('/^[A-Za-z][A-Za-z0-9_]{0,39}$/', $n);
        switch ($o['op']) {
            case 'ga_key_event_add':
                if (!$okName($event)) {
                    throw new RuntimeException('"' . mb_substr($event, 0, 60) . '" is not an event name Google Analytics takes.');
                }
                if (collect($ga['keyEvents'])->contains('eventName', $event)) {
                    $r['skipped'][] = $event . ' was counted as a key event already';

                    return;
                }
                $k = $api->addKeyEvent($pid, $event, ($o['counting'] ?? '') === 'once_per_session' ? 'ONCE_PER_SESSION' : 'ONCE_PER_EVENT');
                $ga['keyEvents'][] = ['eventName' => $event, 'countingMethod' => $k['countingMethod'] ?? '', 'name' => $k['name'] ?? ''];
                $log('ga', $o['op'], $k['name'] ?? null, 'Google Analytics counts "' . $event . '" as a key event now', null, ['property' => $pid, 'name' => $k['name'] ?? '', 'eventName' => $event, 'countingMethod' => $k['countingMethod'] ?? null]);

                return;
            case 'ga_key_event_remove':
                $k = collect($ga['keyEvents'])->firstWhere('eventName', $event);
                if (!$k || empty($k['name'])) {
                    $r['skipped'][] = $event . ' was not a key event';

                    return;
                }
                $api->deleteKeyEvent($k['name']);
                $ga['keyEvents'] = array_values(array_filter($ga['keyEvents'], fn ($x) => $x['eventName'] !== $event));
                $log('ga', $o['op'], $k['name'], 'Google Analytics does not count "' . $event . '" as a key event any more', ['property' => $pid, 'eventName' => $event, 'countingMethod' => $k['countingMethod']], null);

                return;
            case 'ga_retention_14_months':
                $was = is_string($ga['dataRetention']) ? $ga['dataRetention'] : '';
                if ((GaAdmin::RETENTION_MONTHS[$was] ?? 0) >= 14) {
                    $r['skipped'][] = 'Google Analytics keeps its data ' . GaAdmin::RETENTION_MONTHS[$was] . ' months already';

                    return;
                }
                $now = $api->setRetention($pid, 'FOURTEEN_MONTHS');
                if (($now['eventDataRetention'] ?? '') !== 'FOURTEEN_MONTHS') {
                    throw new RuntimeException('Google Analytics did not keep the 14 months (it says ' . ($now['eventDataRetention'] ?? 'nothing') . ').');
                }
                $ga['dataRetention'] = 'FOURTEEN_MONTHS';
                $log('ga', $o['op'], 'properties/' . $pid . '/dataRetentionSettings', 'Google Analytics keeps its data 14 months now (it was ' . (GaAdmin::RETENTION_MONTHS[$was] ?? '?') . ')', ['property' => $pid, 'eventDataRetention' => $was ?: 'TWO_MONTHS'], ['property' => $pid, 'eventDataRetention' => 'FOURTEEN_MONTHS']);

                return;
            case 'ga_enhanced_on':
                if (!$ga['stream'] || !is_array($ga['enhancedMeasurement']) || isset($ga['enhancedMeasurement']['error'])) {
                    throw new RuntimeException('The website has no data stream in Google Analytics that DS AXIS can read.' . (isset($ga['enhancedMeasurement']['error']) ? ' ' . $ga['enhancedMeasurement']['error'] : ''));
                }
                $was = $ga['enhancedMeasurement'];
                $set = [];
                foreach (array_unique((array) ($o['features'] ?? [])) as $f) {
                    $field = GaAdmin::FEATURES[$f] ?? null;
                    if ($field && empty($was[$field])) {
                        $set[$field] = true;
                    }
                }
                if ($set && empty($was['streamEnabled'])) {
                    $set['streamEnabled'] = true;
                }
                if (!$set) {
                    $r['skipped'][] = 'those enhanced measurement features were on already';

                    return;
                }
                $now = $api->setEnhanced($ga['stream'], $set);
                $off = array_keys(array_filter($set, fn ($v, $k) => empty($now[$k]), ARRAY_FILTER_USE_BOTH));
                if ($off) {
                    throw new RuntimeException('Google Analytics did not turn on ' . implode(', ', $off) . '.');
                }
                $ga['enhancedMeasurement'] = array_merge($was, $set);
                $names = array_map(fn ($f) => str_replace('_', ' ', (string) array_search($f, GaAdmin::FEATURES, true) ?: $f), array_keys(array_diff_key($set, ['streamEnabled' => 1])));
                $log('ga', $o['op'], $ga['stream'], 'Google Analytics measures ' . implode(', ', $names) . ' now (enhanced measurement)', ['property' => $pid, 'stream' => $ga['stream'], 'values' => array_map(fn ($k) => (bool) ($was[$k] ?? false), array_combine(array_keys($set), array_keys($set)))], ['property' => $pid, 'stream' => $ga['stream'], 'values' => $set]);

                return;
            case 'ga_event_rule_add':
                if (!$okName($event)) {
                    throw new RuntimeException('"' . mb_substr($event, 0, 60) . '" is not an event name Google Analytics takes.');
                }
                if (!$ga['stream']) {
                    throw new RuntimeException('The website has no data stream in Google Analytics.');
                }
                if (collect(is_array($ga['eventCreateRules']) ? $ga['eventCreateRules'] : [])->contains('destinationEvent', $event)) {
                    $r['skipped'][] = 'Google Analytics makes "' . $event . '" already';

                    return;
                }
                $conds = [];
                foreach (array_slice((array) ($o['conditions'] ?? []), 0, 10) as $c) {
                    $field = trim((string) ($c['field'] ?? ''));
                    $value = trim((string) ($c['value'] ?? ''));
                    if (!preg_match('/^[a-z][a-z0-9_]{0,39}$/', $field) || $value === '' || mb_strlen($value) > 100 || !isset(GaAdmin::MATCH[$c['match'] ?? ''])) {
                        throw new RuntimeException('A condition for "' . $event . '" was not one Google Analytics takes.');
                    }
                    $conds[] = ['field' => $field, 'comparisonType' => GaAdmin::MATCH[$c['match']], 'value' => $value];
                }
                if (!$conds) {
                    throw new RuntimeException('"' . $event . '" needs at least one condition.');
                }
                $rule = $api->addRule($ga['stream'], ['destinationEvent' => $event, 'eventConditions' => $conds, 'sourceCopyParameters' => true]);
                $ga['eventCreateRules'][] = ['name' => $rule['name'] ?? '', 'destinationEvent' => $event, 'conditions' => $conds];
                $say = implode(' and ', array_map(fn ($c) => $c['field'] . ' ' . strtolower(str_replace('_', ' ', $c['comparisonType'])) . ' "' . $c['value'] . '"', $conds));
                $log('ga', $o['op'], $rule['name'] ?? null, 'Google Analytics makes a "' . $event . '" event when ' . $say, null, ['property' => $pid, 'name' => $rule['name'] ?? '', 'rule' => $rule]);

                return;
            case 'ga_custom_dimension_add':
                $param = trim((string) ($o['param'] ?? ''));
                $name = mb_substr(trim((string) ($o['name'] ?? '')) ?: $param, 0, 82);
                $scope = ($o['scope'] ?? '') === 'user' ? 'USER' : 'EVENT';
                if (!$okName($param)) {
                    throw new RuntimeException('"' . mb_substr($param, 0, 60) . '" is not a parameter name Google Analytics takes.');
                }
                if (collect(is_array($ga['customDimensions']) ? $ga['customDimensions'] : [])->contains(fn ($d) => ($d['parameterName'] ?? '') === $param && ($d['scope'] ?? '') === $scope)) {
                    $r['skipped'][] = '"' . $param . '" was a custom dimension already';

                    return;
                }
                $d = $api->addDimension($pid, ['parameterName' => $param, 'displayName' => $name, 'scope' => $scope]);
                $log('ga', $o['op'], $d['name'] ?? null, 'Google Analytics reports "' . $param . '" as the custom dimension "' . $name . '" now', null, ['property' => $pid, 'name' => $d['name'] ?? '', 'parameterName' => $param]);

                return;
        }
    }

    private static function kwOps(SeoSite $site, array $kw, array $add, array $remove, array &$r, callable $log): void
    {
        $add = array_values(array_diff($add, $remove));
        $list = fn (array $w) => '"' . implode('", "', array_slice($w, 0, 12)) . '"' . (count($w) > 12 ? ' and ' . (count($w) - 12) . ' more' : '');
        // DS AXIS's own list
        if ($remove) {
            $x = Tracked::axisRemove($site, $remove);
            if ($x['removed']) {
                $log('axis', 'kw_track_remove', null, 'DS AXIS stopped tracking ' . $list($x['removed']), null, $x);
            }
            if ($x['notThere']) {
                $r['skipped'][] = 'DS AXIS was not tracking ' . $list($x['notThere']);
            }
        }
        if ($add) {
            $x = Tracked::axisAdd($site, $add);
            if ($x['added']) {
                $log('axis', 'kw_track_add', null, 'DS AXIS tracks ' . $list($x['added']) . ' now', null, $x);
            }
            if ($x['already']) {
                $r['skipped'][] = 'DS AXIS tracked ' . $list($x['already']) . ' already';
            }
        }
        // the Ubersuggest project
        $ub = $kw['ubersuggest'] ?? [];
        if (empty($ub['connected']) || empty($ub['_project'])) {
            $r['notes'][] = ($ub['why'] ?? 'Ubersuggest is not connected.') . ' Its rank tracking was not changed.';

            return;
        }
        try {
            $x = Tracked::ubChange($ub['_ub'], $ub['_project'], $add, $remove);
        } catch (UbError $e) {
            $r['failed'][] = Tracked::ubSaid($e);

            return;
        } catch (RuntimeException $e) {
            $r['failed'][] = $e->getMessage();

            return;
        }
        if ($x['lost']) {
            $r['failed'][] = 'Ubersuggest dropped ' . count($x['lost']) . ' tracked keyword(s) by itself (' . implode(', ', array_slice($x['lost'], 0, 5)) . '); DS AXIS put them back.';
        }
        if ($x['added'] || $x['removed']) {
            $label = trim(($x['removed'] ? 'Ubersuggest stopped tracking ' . $list($x['removed']) . '. ' : '') . ($x['added'] ? 'Ubersuggest tracks ' . $list($x['added']) . ' now.' : ''));
            $log('ubersuggest', 'kw_track', $x['projectId'], $label, null, $x);
        }
        if ($x['already']) {
            $r['skipped'][] = 'Ubersuggest tracked ' . $list($x['already']) . ' already';
        }
        if ($x['notThere']) {
            $r['skipped'][] = 'Ubersuggest was not tracking ' . $list($x['notThere']);
        }
        if ($x['kept']) {
            $r['left'][] = 'Ubersuggest kept ' . $list($x['kept']) . ' in its rank tracking (its connection could not take them out). Take them out there: Projects > ' . $ub['project'] . ' > Rank Tracking, tick them, Delete.';
        }
        if ($x['noRoom']) {
            $r['left'][] = 'Ubersuggest\'s plan has room for ' . $x['limit'] . ' tracked keywords in the ' . $ub['project'] . ' project and it is full, so ' . $list($x['noRoom']) . ' did not fit (DS AXIS tracks them). Take out keywords you do not need in Ubersuggest, or write in the note for the AI which ones to drop, then press Try again.';
        }
    }

    /** Buttons to the screens the steps are about. */
    private static function links(array $about, array $state, array $r, array $steps): array
    {
        if (!$steps && !$r['failed']) {
            return [];
        }
        $out = [];
        $ga = $state['ga'] ?? null;
        if (in_array('ga', $about, true) && $ga && (!empty($ga['property']) || !empty($ga['_property']))) {
            $out[] = ['label' => 'Open Google Analytics', 'url' => GaAdmin::adminUrl((string) ($ga['property'] ?? $ga['_property']), $ga['account'] ?? null)];
        }
        if (in_array('keywords', $about, true) && preg_match('/ubersuggest/i', implode(' ', $steps))) {
            $out[] = ['label' => 'Open Ubersuggest', 'url' => self::UB_HOME];
        }

        return $out;
    }

    // ------------------------------------------------------------------ Undo

    public static function undo(SeoAccountChange $c, string $who): string
    {
        if ($c->undoneAt) {
            throw new RuntimeException('It is undone already.');
        }
        $a = (array) $c->after;
        $b = (array) $c->before;
        switch ($c->service) {
            case 'ga':
                [$creds] = GoogleAuth::credentials(SeoSetting::for((int) $c->usersId));
                if (!$creds) {
                    throw new RuntimeException('There is no Google service account key in SEO Manager > Settings.');
                }
                $ga = new GaAdmin($creds);
                try {
                    match ($c->op) {
                        'ga_key_event_add' => $ga->deleteKeyEvent((string) $a['name']),
                        'ga_key_event_remove' => $ga->addKeyEvent((string) $b['property'], (string) $b['eventName'], (string) ($b['countingMethod'] ?: 'ONCE_PER_EVENT')),
                        'ga_retention_14_months' => $ga->setRetention((string) $b['property'], (string) $b['eventDataRetention']),
                        'ga_enhanced_on' => $ga->setEnhanced((string) $b['stream'], array_map('boolval', (array) $b['values'])),
                        'ga_event_rule_add' => $ga->deleteRule((string) $a['name']),
                        'ga_custom_dimension_add' => $ga->archiveDimension((string) $a['name']),
                    };
                } catch (GaError $e) {
                    if ($e->kind !== GaError::GONE) {   // gone already: nothing to take back
                        throw $e;
                    }
                }
                break;
            case 'axis':
                if ($c->op === 'ga_leave_out') {   // the robot visits count in DS AXIS's numbers again
                    $site = SeoSite::find($c->siteId);
                    if ($site) {
                        LeaveOut::remove($site, (array) ($a['groups'] ?? []));
                    }
                    break;
                }
                Tracked::axisUndo($a, $c->op);
                break;
            case 'ubersuggest':
                $ub = UbConnect::for((int) $c->usersId);
                if (!$ub->connected()) {
                    throw new RuntimeException('Ubersuggest is not connected in SEO Manager > Settings.');
                }
                try {
                    Tracked::ubUndo($ub, $a);
                } catch (UbError $e) {
                    throw new RuntimeException(Tracked::ubSaid($e));
                }
                break;
            default:
                throw new RuntimeException('DS AXIS does not know how to undo this.');
        }
        $c->update(['undoneAt' => Carbon::now(), 'undoneBy' => mb_substr($who, 0, 80)]);
        $i = $c->itemId ? SeoPlanItem::active()->find($c->itemId) : null;
        if ($i) {
            if ($i->status === SeoPlanItem::DONE && $i->doneBy === self::WHO) {
                Plans::reopen($i);
            }
            $i->update(['acctState' => 'undone', 'acctNote' => 'Undone by ' . mb_substr($who, 0, 80) . ': ' . $c->label, 'acctSteps' => null, 'acctAt' => Carbon::now()]);
            Plans::forget((int) $i->usersId);
        }

        return 'Undone: ' . $c->label . '.';
    }
}
