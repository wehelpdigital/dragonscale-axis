<?php

namespace App\Services\FbFriends;

use App\Models\FbfBatch;
use App\Models\FbfPerson;
use Carbon\Carbon;

/**
 * Facebook > Friend finder: who gets a friend request in each division (2026-12-20).
 *
 *   groups   (influencers in groups)  a professional account AND enough followers (15,000)
 *                                     AND posting every week on average (one a week over the
 *                                     last 8 weeks)
 *   friends  (friends of friends)     enough followers OR enough friends; a professional
 *                                     account and posts a week only when asked for
 *
 * Every number is in the Settings and can be changed for one batch; 0 turns a number off.
 * What passes goes to the AI (FbFriendScore). Someone left out has a skipCode, so when the
 * numbers change they are looked at again with what was read (rejudge), and the other
 * division's batch may take them over once when they fit its rules (adopt).
 */
class FbFriendRules
{
    /** skipCode of someone in line because the admin said "Send a request anyway": the rules leave them alone. */
    public const FORCED = 'forced';

    /** Left out by the rules or the score, not by how they are connected: may come back. */
    public const CAN_RETURN = ['pro', 'reach', 'posts', 'unread', 'score'];

    /** What was read of a profile is used again for this many days; after it the profile is read again. */
    public const FRESH_DAYS = 45;

    /** Topics to pick for friends of friends, with the words that point to them (English and Tagalog). */
    public const TOPICS = [
        'Agriculture' => ['agri', 'farm', 'magsasaka', 'bukid', 'sakahan', 'crop', 'palay', 'rice', 'livestock', 'poultry', 'piggery', 'fertilizer',
            'agronom', 'irrigation', 'cooperative', 'kooperatiba', 'aquaculture', 'fisheries', 'orchard', 'plant nursery', 'philrice'],
        'Technology' => ['tech', 'software', 'developer', 'programmer', 'engineer', 'computer', 'data ', 'cyber', 'saas', 'startup', 'web ', 'cloud',
            'robotics', 'automation', 'information technology'],
        'Business' => ['business', 'negosyo', 'owner', 'founder', 'co-founder', 'ceo', 'president', 'director', 'entrepreneur', 'manager', 'company', 'enterprise',
            'trading', 'franchise', 'dti '],
        'Marketing & media' => ['marketing', 'advertising', 'media', 'brand', 'digital creator', 'content creator', 'vlogger', 'blogger', 'influencer', 'journalist',
            'reporter', 'radio', 'broadcast', 'editor', 'seo '],
        'Travel & tourism' => ['travel', 'tourism', 'tourist', 'tour guide', 'tour operator', 'tours', 'resort', 'hotel', 'hospitality', 'airline', 'island', 'beach', 'diving'],
        'Gaming' => ['game', 'gaming', 'gamer', 'esports', 'streamer', 'chess', 'twitch', 'tournament'],
        'Education' => ['teacher', 'professor', 'instructor', 'school', 'university', 'college', 'educator', 'trainer', 'tesda', 'deped', 'principal', 'research'],
        'Government & community' => ['mayor', 'councilor', 'kagawad', 'barangay', 'governor', 'congress', 'public servant', 'municipal', 'city hall', 'department of',
            'ngo', 'foundation', 'association', 'rotary', 'chairman', 'advocate'],
        'Food' => ['food', 'chef', 'restaurant', 'cafe', 'coffee', 'bakery', 'catering', 'kusina', 'cook', 'kitchen'],
        'Finance & real estate' => ['financ', 'bank', 'invest', 'insurance', 'accountant', 'cpa', 'real estate', 'realty', 'broker', 'property', 'crypto', 'trader'],
        'Health & fitness' => ['doctor', 'nurse', 'health', 'medical', 'hospital', 'clinic', 'fitness', 'gym', 'coach', 'veterinar', 'nutrition', 'wellness'],
    ];

    /** What a person needs in a batch: its own numbers, else its division's in the Settings. */
    public static function needs(?FbfBatch $b, array $c): array
    {
        $friends = $b && $b->fromFriends();
        $own = fn (string $k, $else) => $b && $b->{$k} !== null ? $b->{$k} : $else;

        return [
            'source' => $friends ? 'friends' : 'groups',
            'scoreMin' => max(0, min(100, (int) $own('scoreMin', $friends ? $c['fofScoreMin'] : $c['scoreMin']))),
            'minFollowers' => max(0, min(10000000, (int) $own('minFollowers', $friends ? $c['fofMinFollowers'] : $c['minFollowers']))),
            'minFriends' => $friends ? max(0, min(5000, (int) $own('minFriends', $c['fofMinFriends']))) : 0,
            'needPro' => (bool) $own('needPro', $friends ? $c['fofNeedPro'] : $c['needPro']),
            'minPostsWeek' => max(0.0, min(50.0, round((float) $own('minPostsWeek', $friends ? $c['fofMinPostsWeek'] : $c['minPostsWeek']), 1))),
            'weeks' => $c['activeWeeks'],
        ];
    }

    /** Why the rules leave someone out: [skipCode, the words], or null when they pass. */
    public static function judge(FbfPerson $p, array $need): ?array
    {
        if ($need['needPro'] && ! $p->creator) {
            return ['pro', 'Not a professional account: a personal profile.'];
        }
        $n = fn ($v) => number_format((int) $v);
        if ($need['source'] === 'groups') {
            if ($need['minFollowers'] > 0 && $p->followers === null) {
                return ['unread', 'Their followers are not shown (needs ' . $n($need['minFollowers']) . ').'];
            }
            if ($p->followers !== null && $p->followers < $need['minFollowers']) {
                return ['reach', $n($p->followers) . ' followers (fewer than ' . $n($need['minFollowers']) . ').'];
            }
        } else {
            // followers or friends, whichever is asked for; one of them is enough
            $asked = array_filter(['followers' => $need['minFollowers'], 'friends' => $need['minFriends']]);
            $has = ['followers' => $p->followers, 'friends' => $p->friendsCount];
            $met = array_filter($asked, fn ($min, $k) => $has[$k] !== null && $has[$k] >= $min, ARRAY_FILTER_USE_BOTH);
            if ($asked && ! $met) {
                $needs = implode(' or ', array_map(fn ($k) => $n($asked[$k]) . ' ' . $k, array_keys($asked)));
                $known = array_filter($has, fn ($v) => $v !== null);
                if (! $known) {
                    return ['unread', 'Neither their followers nor their friends are shown (needs ' . $needs . ').'];
                }

                return ['reach', implode(', ', array_map(fn ($k) => $n($known[$k]) . ' ' . $k, array_keys($known))) . ' (needs ' . $needs . ').'];
            }
        }
        if ($need['minPostsWeek'] > 0) {
            $min = self::trim($need['minPostsWeek']);
            if ($p->postsWeek === null) {
                return ['unread', 'When they posted could not be read (needs ' . $min . ' a week).'];
            }
            if ($p->postsWeek < $need['minPostsWeek']) {
                return ['posts', self::trim($p->postsWeek) . ' posts a week over the last ' . $need['weeks'] . ' weeks (fewer than ' . $min . ').'];
            }
        }

        return null;
    }

    /** The rules in words, for the pages: ["A professional account", "15,000+ followers", ...]. @return list<string> */
    public static function words(array $need): array
    {
        $n = fn ($v) => number_format((int) $v);
        $reach = array_filter([$need['minFollowers'] ? $n($need['minFollowers']) . '+ followers' : '', $need['minFriends'] ? $n($need['minFriends']) . '+ friends' : '']);

        return array_values(array_filter([
            $need['needPro'] ? 'A professional account' : '',
            implode(' or ', $reach),
            $need['minPostsWeek'] > 0 ? self::trim($need['minPostsWeek']) . '+ posts a week over the last ' . $need['weeks'] . ' weeks' : '',
            'AI score ' . $need['scoreMin'] . '+',
        ]));
    }

    /** 1.0 → "1", 2.5 → "2.5". */
    public static function trim(float $v): string
    {
        return rtrim(rtrim(number_format($v, 1, '.', ''), '0'), '.');
    }

    /** How many posts the extension should date on a profile: enough to be sure of the posts a week, 40 at most. */
    public static function postsToRead(array $need): int
    {
        return max(6, min(40, (int) ceil($need['minPostsWeek'] * $need['weeks'])));
    }

    /**
     * Posts a week from the dates read on a profile (unix seconds). $complete: the whole
     * window was read, so it is the count over the weeks; otherwise the reading stopped
     * part way (enough posts, or the page stopped loading) and it is the pace over the days
     * that were read, one week at least. {postsWeek, weeksPosted, lastPostAt}; postsWeek is
     * null when no date could be read and the window was not read through.
     */
    public static function activity(array $dates, bool $complete, int $weeks, Carbon $now): array
    {
        $nowTs = $now->getTimestamp();
        $week = 7 * 86400;
        $dates = array_values(array_filter(array_map('intval', $dates), fn ($t) => $t > 1000000000 && $t <= $nowTs + 86400));
        $in = array_values(array_filter($dates, fn ($t) => $t >= $nowTs - $weeks * $week));
        $seen = [];
        foreach ($in as $t) {
            $seen[min($weeks - 1, max(0, intdiv($nowTs - $t, $week)))] = true;
        }
        $rate = null;
        if ($complete) {
            $rate = count($in) / $weeks;
        } elseif ($in) {
            $rate = count($in) / min($weeks, max(1, ($nowTs - min($in)) / $week));
        }

        return [
            'postsWeek' => $rate === null ? null : round(min(999, $rate), 1),
            'weeksPosted' => $rate === null ? null : count($seen),
            'lastPostAt' => $dates ? Carbon::createFromTimestamp(max($dates), 'Asia/Manila') : null,
        ];
    }

    // ------------------------------------------------------------------
    // Topics (friends of friends)
    // ------------------------------------------------------------------

    /** The words that point to the topics given (a topic the admin typed: its own words). @return list<string> */
    public static function topicWords(array $topics): array
    {
        $out = [];
        foreach ($topics as $topic) {
            $known = collect(self::TOPICS)->first(fn ($words, $name) => mb_strtolower($name) === mb_strtolower(trim((string) $topic)));
            $out = array_merge($out, $known ?: array_filter(preg_split('/[^\p{L}\p{N}]+/u', mb_strtolower((string) $topic)), fn ($w) => mb_strlen($w) >= 3));
        }

        return array_values(array_unique($out));
    }

    /** How many of the words start a word of the text (a word ending in a space is a whole word). */
    public static function hits(?string $text, array $words): int
    {
        $text = trim(mb_strtolower((string) $text));
        if ($text === '') {
            return 0;
        }

        return count(array_filter($words, fn ($w) => preg_match('/(?<![\p{L}\p{N}])' . preg_quote(rtrim($w), '/') . (str_ends_with($w, ' ') ? '(?![\p{L}\p{N}])' : '') . '/u', $text) === 1));
    }

    /** Who to read first in a friends list: topic words beside their name, then mutual friends. */
    public static function hint(?string $about, ?int $mutual, array $words): int
    {
        return min(60000, self::hits($about, $words) * 1000 + min(999, (int) $mutual));
    }

    // ------------------------------------------------------------------
    // Looking again at people already read
    // ------------------------------------------------------------------

    /**
     * The numbers changed (Settings, or one batch): the people read and not asked yet are
     * judged again with what was read, in every batch not finished. Ones the admin put in
     * line or left out are left alone. {in: back toward a request, out: left out now}.
     */
    public static function rejudge(int $uid, array $c, ?FbfBatch $only = null): array
    {
        $in = $out = 0;
        $batches = $only ? collect([$only]) : FbfBatch::active()->forUser($uid)->where('status', '!=', 'done')->get();
        foreach ($batches as $b) {
            $need = self::needs($b, $c);
            $people = FbfPerson::active()->forUser($uid)->where('batchId', $b->id)->whereNotNull('lookedAt')
                ->where(fn ($q) => $q->whereIn('status', ['looked', 'queued'])->orWhere(fn ($q) => $q->where('status', 'skipped')->whereIn('skipCode', self::CAN_RETURN)))
                ->where(fn ($q) => $q->whereNull('skipCode')->orWhere('skipCode', '!=', self::FORCED));
            foreach ($people->get() as $p) {
                $was = $p->status;
                $no = self::judge($p, $need);
                if ($no && $no[0] === 'unread' && $p->skipCode !== 'unread') {
                    // what the new numbers ask about was never read: the profile is read again
                    $p->forceFill(['status' => 'found', 'attempts' => 0, 'skipCode' => null, 'skipReason' => null]);
                } elseif ($no) {
                    $p->forceFill(['status' => 'skipped', 'skipCode' => $no[0], 'skipReason' => $no[1]]);
                } elseif ($p->score === null) {
                    $p->forceFill(['status' => 'looked', 'skipCode' => null, 'skipReason' => null]);
                } else {
                    self::byScore($p, $need);
                }
                if ($p->isDirty()) {
                    $p->save();
                }
                $in += $was === 'skipped' && $p->status !== 'skipped' ? 1 : 0;
                $out += $was !== 'skipped' && $p->status === 'skipped' ? 1 : 0;
            }
        }

        return ['in' => $in, 'out' => $out];
    }

    /** "3 people already read fit now, 2 waiting are left out now." after saving; empty when nothing changed. */
    public static function changed(array $r): string
    {
        $parts = array_filter([
            $r['in'] ? number_format($r['in']) . ($r['in'] === 1 ? ' person already read fits' : ' people already read fit') . ' now' : '',
            $r['out'] ? number_format($r['out']) . ($r['out'] === 1 ? ' waiting person is' : ' waiting people are') . ' left out now' : '',
        ]);

        return $parts ? ' ' . implode(', ', $parts) . '.' : '';
    }

    /** In line for a request or left out, by the score they have. */
    public static function byScore(FbfPerson $p, array $need): void
    {
        $pass = (int) $p->score >= $need['scoreMin'];
        $p->forceFill([
            'status' => $pass ? 'queued' : 'skipped', 'skipCode' => $pass ? null : 'score',
            'skipReason' => $pass ? null : 'AI score ' . (int) $p->score . ' (needs ' . $need['scoreMin'] . ').',
        ]);
    }

    /**
     * Someone found again by another batch. A person is kept once, so nobody is asked twice;
     * but one the rules left out elsewhere may move to this batch, once, when they fit it
     * (4,000 friends are nothing to the influencers' rules, for a friend of a friend they
     * do), and so may people a finished batch never got to. True when they moved.
     */
    public static function adopt(FbfPerson $p, ?FbfBatch $to, array $c, Carbon $now, array $via): bool
    {
        if (! $to || (int) $p->batchId === (int) $to->id || $p->delete_status !== 'active') {
            return false;
        }
        $old = $p->batch;
        $ended = ! $old || $old->delete_status !== 'active' || $old->status === 'done';
        $leftOut = $p->status === 'skipped' && in_array($p->skipCode, self::CAN_RETURN, true) && ! $p->adoptedFrom;
        if (! $leftOut && ! ($ended && in_array($p->status, ['found', 'looked', 'queued'], true) && $p->skipCode !== self::FORCED)) {
            return false;
        }
        $status = 'found';
        if ($p->lookedAt && $p->lookedAt->gte($now->copy()->subDays(self::FRESH_DAYS))) {
            if (self::judge($p, self::needs($to, $c))) {
                return false;
            }
            $status = 'looked';
        }
        $p->forceFill($via + [
            'adoptedFrom' => $p->batchId, 'batchId' => $to->id, 'status' => $status, 'attempts' => 0, 'skipCode' => null, 'skipReason' => null, 'lastError' => null,
            'score' => null, 'scoreInfluence' => null, 'scoreFit' => null, 'scoreReason' => null, 'scoredAt' => null, 'topics' => null,
        ])->save();

        return true;
    }
}
