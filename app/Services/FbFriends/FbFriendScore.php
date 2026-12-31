<?php

namespace App\Services\FbFriends;

use App\Models\FbfBatch;
use App\Models\FbfPerson;
use App\Models\FbfSetting;
use App\Services\Studio\StudioText;
use Carbon\Carbon;

/**
 * The friend finder's AI (2026-12-17): the people whose profile was read are scored
 * by the Studio's AI (Studio > Settings: Claude first when it has a key), a few at a
 * time, by the batch they were found for (2026-12-18; its name and "who to look for"):
 *
 *   influence 0-100  how many people they reach (followers, how their posts do, how
 *                    active they are; a creator or public figure counts)
 *   fit 0-100        influencers in groups: how closely their work and posts match the
 *                    batch's "who we look for". Friends of friends (2026-12-20): how much
 *                    they are interested in or connected to the batch's topics, and how
 *                    near they are (mutual friends); the topics they match are kept
 *   score            influence and fit weighed by division (WEIGHTS), with a one-line reason
 *
 * A score of at least the batch's scoreMin (else the Settings') queues them for a friend
 * request; lower ones are not asked. The rules (FbFriendRules) were passed before.
 * Run by `php artisan studio:fb-friends` (every five minutes).
 */
class FbFriendScore
{
    /** People in one AI call. */
    public const BATCH = 8;

    /** Calls per run at most. */
    public const CALLS = 3;

    /** How much the influence counts, by division; the fit is the rest. */
    public const WEIGHTS = ['groups' => 0.55, 'friends' => 0.35];

    /** People the AI could not score wait this long before the next try. */
    public const RETRY_MINUTES = 30;

    public static function combine(int $influence, int $fit, string $source = 'groups'): int
    {
        $w = self::WEIGHTS[$source] ?? self::WEIGHTS['groups'];

        return (int) round(max(0, min(100, $influence)) * $w + max(0, min(100, $fit)) * (1 - $w));
    }

    /** Scores waiting people (every admin, the people of their batches). Returns how many were scored. */
    public static function run(?Carbon $now = null): int
    {
        if (! FbFriends::installed() || ! StudioText::available()) {
            return 0;
        }
        $now = $now ?: FbFriends::now();
        $done = 0;
        $calls = 0;
        $users = FbfPerson::active()->where('status', 'looked')->whereNotNull('batchId')->distinct()->pluck('usersId');
        foreach ($users as $uid) {
            $c = FbFriendPace::cfg(FbfSetting::for((int) $uid));
            // (people the AI could not score are tried again after RETRY_MINUTES, so a failing AI is not called every 5 minutes)
            $byBatch = FbfPerson::active()->forUser($uid)->with('friend')->where('status', 'looked')->whereNotNull('batchId')
                ->where(fn ($q) => $q->whereNull('lastError')->orWhere('updated_at', '<=', $now->copy()->subMinutes(self::RETRY_MINUTES)))
                ->orderBy('lookedAt')->limit(self::BATCH * self::CALLS)->get()->groupBy('batchId');
            foreach ($byBatch as $batchId => $people) {
                $batch = FbfBatch::forUser($uid)->find((int) $batchId);
                foreach ($people->chunk(self::BATCH) as $few) {
                    if ($calls >= self::CALLS) {
                        return $done;
                    }
                    $calls++;
                    $done += self::scoreBatch($few->values()->all(), $batch, $c, $now);
                }
            }
        }

        return $done;
    }

    /** One AI call for a few people of one batch; their status follows the score. */
    public static function scoreBatch(array $people, ?FbfBatch $batch, array $c, Carbon $now): int
    {
        $need = FbFriendRules::needs($batch, $c);
        $friends = $need['source'] === 'friends';
        $rows = [];
        foreach ($people as $p) {
            $rows[] = array_filter([
                'id' => $p->id, 'name' => $p->name, 'followers' => $p->followers, 'friends' => $p->friendsCount,
                'professionalAccount' => $p->creator, 'category' => $p->category, 'bio' => $p->bio ? mb_substr($p->bio, 0, 400) : null,
                'work' => $p->work, 'location' => $p->location,
                'postsAWeek' => $p->postsWeek, 'weeksWithAPost' => $p->weeksPosted !== null ? $p->weeksPosted . ' of the last ' . $need['weeks'] : null,
                'mutualFriends' => $p->mutualFriends,
                'friendOf' => $friends && $p->friend ? array_filter(['name' => $p->friend->name, 'about' => $p->friend->about]) : null,
                'lineInTheFriendsList' => $friends ? $p->seenText : null,
                'inTheGroup' => $p->groupId ? ['posts' => $p->postsSeen, 'comments' => $p->commentsSeen, 'said' => $p->seenText] : null,
                'recentPosts' => $p->recentPosts, 'avgReactionsCommentsShares' => $p->avgEngagement,
            ], fn ($v) => $v !== null && $v !== '' && $v !== []);
        }
        $topics = $batch ? $batch->topicList() : [];
        $first = $people ? reset($people) : null;
        $who = self::who((int) ($batch->usersId ?? ($first->usersId ?? 0)));
        $system = $friends ? self::friendsPrompt($who) : self::groupsPrompt($need, $who);
        $user = 'Batch: ' . ($batch->name ?? 'not set') . "\n"
            . ($friends ? 'Topics: ' . ($topics ? implode('; ', $topics) : 'none given, use the words below') . "\n" : '')
            . 'Who we look for: ' . (trim((string) ($batch->lookFor ?? '')) ?: ($friends ? 'people with a real interest or role in the topics' : '')) . "\n\n"
            . 'People (JSON):' . "\n" . json_encode($rows, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        try {
            $answer = StudioText::json(StudioText::complete($system, $user, $friends ? 1600 : 1200, 0.2));
        } catch (\Throwable $e) {
            foreach ($people as $p) {
                $p->forceFill(['lastError' => mb_substr('The AI could not score them yet: ' . $e->getMessage(), 0, 500)])->save();
            }

            return 0;
        }
        $byId = [];
        foreach (is_array($answer) ? $answer : [] as $item) {
            if (is_array($item) && isset($item['id'])) {
                $byId[(int) $item['id']] = $item;
            }
        }
        $done = 0;
        foreach ($people as $p) {
            $item = $byId[(int) $p->id] ?? null;
            if (! $item || ! is_numeric($item['influence'] ?? null) || ! is_numeric($item['fit'] ?? null)) {
                $p->forceFill(['lastError' => 'The AI left them out; scored next time.'])->save();
                continue;
            }
            $influence = max(0, min(100, (int) round($item['influence'])));
            $fit = max(0, min(100, (int) round($item['fit'])));
            $score = self::combine($influence, $fit, $need['source']);
            $reason = mb_substr(trim(preg_replace('/\s+/', ' ', (string) ($item['reason'] ?? ''))), 0, 300) ?: null;
            $p->forceFill([
                'score' => $score, 'scoreInfluence' => $influence, 'scoreFit' => $fit, 'scoreReason' => $reason, 'scoredAt' => $now, 'lastError' => null,
                'topics' => $friends ? (self::matched($item['topics'] ?? null, $topics) ?: null) : null,
            ]);
            FbFriendRules::byScore($p, $need);
            $p->save();
            $done++;
        }

        return $done;
    }

    /** The batch's topics the AI named, spelled as the batch has them. */
    private static function matched($said, array $topics): array
    {
        $said = array_map(fn ($t) => mb_strtolower(trim((string) $t)), array_filter(is_array($said) ? $said : [], 'is_scalar'));

        return array_values(array_filter($topics, fn ($t) => in_array(mb_strtolower($t), $said, true)));
    }

    /**
     * (2026-12-31) Whose profile the requests go from: the name the extension read on it (friend_self),
     * else the admin's own name. Every admin has their own.
     */
    private static function who(int $uid): string
    {
        $name = $uid ? trim((string) (FbfSetting::where('usersId', $uid)->value('selfName') ?: \App\Models\User::whereKey($uid)->value('name'))) : '';

        return $name !== '' ? mb_substr($name, 0, 80) : 'the admin';
    }

    private static function groupsPrompt(array $need, string $who = 'the admin'): string
    {
        return 'You help ' . $who . ' choose people to send Facebook friend requests to from their own personal profile, so they reach more '
            . 'followers in his fields. Rate each person on two things, each 0-100. influence: how many people they reach '
            . '(followers, how much their posts get reactions, comments and shares, how often they post; a creator, public figure '
            . 'or community leader counts; about ' . number_format(max(1000, $need['minFollowers'])) . ' followers with few reactions is the low end, many times that with '
            . 'good engagement is high; many followers but almost no reactions looks bought: low). fit: how closely their '
            . 'work, bio and posts match who we look for; people outside it get under 40. Be strict and honest. '
            . 'Answer with JSON only: an array of {"id": number, "influence": number, "fit": number, '
            . '"reason": "one short plain line, at most 18 words"}, one item for every person given.';
    }

    private static function friendsPrompt(string $who = 'the admin'): string
    {
        return 'You help ' . $who . ' choose friends of their friends to send Facebook friend requests to from their own personal profile. '
            . 'Rate each person on two things, each 0-100. influence: how many people they reach (friends and followers, how much their '
            . 'posts get reactions, comments and shares, how active they are). fit: how strongly they are interested in or connected '
            . 'to the topics given: their work, bio, category and posts are about one of them (high), they lead, sell to or serve people in it '
            . '(high), they only mention it now and then (around 50), nothing shows a link (under 30). Mutual friends and the friend '
            . 'they come through (friendOf) being in the same topic raise the fit a little, never on their own above 50. '
            . 'Judge only from what is given; do not guess from a name. Be strict and honest. '
            . 'Answer with JSON only: an array of {"id": number, "influence": number, "fit": number, '
            . '"topics": ["the topics given that they match, spelled the same; empty when none"], '
            . '"reason": "one short plain line saying the link to the topic, at most 18 words"}, one item for every person given.';
    }
}
