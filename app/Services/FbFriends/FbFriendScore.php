<?php

namespace App\Services\FbFriends;

use App\Models\FbfIndustry;
use App\Models\FbfPerson;
use App\Models\FbfSetting;
use App\Services\Studio\StudioText;
use Carbon\Carbon;

/**
 * The friend finder's AI (2026-12-17): the people whose profile was read are scored
 * by the Studio's AI (Studio > Settings: Claude first when it has a key), a few at a
 * time, by the industry they were found for:
 *
 *   influence 0-100  how many people they reach (followers, how their posts do, how
 *                    active they are; a creator or public figure counts)
 *   fit 0-100        how closely their work and posts match the industry's "who we look for"
 *   score            round(influence × 0.55 + fit × 0.45), with a one-line reason
 *
 * A score of at least scoreMin queues them for a friend request; lower ones are not asked.
 * Run by `php artisan studio:fb-friends` (every five minutes).
 */
class FbFriendScore
{
    /** People in one AI call. */
    public const BATCH = 8;

    /** Calls per run at most. */
    public const CALLS = 3;

    public const WEIGHT_INFLUENCE = 0.55;

    /** People the AI could not score wait this long before the next try. */
    public const RETRY_MINUTES = 30;

    public static function combine(int $influence, int $fit): int
    {
        return (int) round(max(0, min(100, $influence)) * self::WEIGHT_INFLUENCE + max(0, min(100, $fit)) * (1 - self::WEIGHT_INFLUENCE));
    }

    /** Scores waiting people (every admin with the finder on). Returns how many were scored. */
    public static function run(?Carbon $now = null): int
    {
        if (! FbFriends::installed() || ! StudioText::available()) {
            return 0;
        }
        $now = $now ?: FbFriends::now();
        $done = 0;
        $calls = 0;
        foreach (FbfSetting::active()->where('enabled', true)->get() as $s) {
            $c = FbFriendPace::cfg($s);
            // (people the AI could not score are tried again after RETRY_MINUTES, so a failing AI is not called every 5 minutes)
            $groups = FbfPerson::active()->forUser($s->usersId)->where('status', 'looked')->whereNotNull('industryId')
                ->where(fn ($q) => $q->whereNull('lastError')->orWhere('updated_at', '<=', $now->copy()->subMinutes(self::RETRY_MINUTES)))
                ->orderBy('lookedAt')->limit(self::BATCH * self::CALLS)->get()->groupBy('industryId');
            foreach ($groups as $industryId => $people) {
                $industry = FbfIndustry::active()->forUser($s->usersId)->find((int) $industryId);
                foreach ($people->chunk(self::BATCH) as $batch) {
                    if ($calls >= self::CALLS) {
                        return $done;
                    }
                    $calls++;
                    $done += self::scoreBatch($batch->values()->all(), $industry, $c, $now);
                }
            }
        }

        return $done;
    }

    /** One AI call for a few people of one industry; their status follows the score. */
    public static function scoreBatch(array $people, ?FbfIndustry $industry, array $c, Carbon $now): int
    {
        $rows = [];
        foreach ($people as $p) {
            $rows[] = array_filter([
                'id' => $p->id, 'name' => $p->name, 'followers' => $p->followers, 'friends' => $p->friendsCount,
                'creator' => $p->creator, 'category' => $p->category, 'bio' => $p->bio ? mb_substr($p->bio, 0, 400) : null,
                'work' => $p->work, 'location' => $p->location,
                'inTheGroup' => ['posts' => $p->postsSeen, 'comments' => $p->commentsSeen, 'said' => $p->seenText],
                'recentPosts' => $p->recentPosts, 'avgReactionsCommentsShares' => $p->avgEngagement,
            ], fn ($v) => $v !== null && $v !== '');
        }
        $system = 'You help John Tugare choose people to send Facebook friend requests to from his personal profile, so he reaches more '
            . 'followers in his fields. Rate each person on two things, each 0-100. influence: how many people they reach '
            . '(followers, how much their posts get reactions, comments and shares, how active they are; a creator, public figure '
            . 'or community leader counts; under 1,000 followers is low, 10,000+ with good engagement is high). fit: how closely their '
            . 'work, bio and posts match the target industry described; people outside it get under 40. Be strict and honest: '
            . 'most people are not influencers. Answer with JSON only: an array of {"id": number, "influence": number, "fit": number, '
            . '"reason": "one short plain line, at most 18 words"}, one item for every person given.';
        $user = 'Target industry: ' . ($industry->name ?? 'not set') . "\n"
            . 'Who we look for: ' . trim((string) ($industry->lookFor ?? '')) . "\n\n"
            . 'People (JSON):' . "\n" . json_encode($rows, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        try {
            $answer = StudioText::json(StudioText::complete($system, $user, 1200, 0.2));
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
            $score = self::combine($influence, $fit);
            $reason = mb_substr(trim(preg_replace('/\s+/', ' ', (string) ($item['reason'] ?? ''))), 0, 300) ?: null;
            $pass = $score >= $c['scoreMin'];
            $p->forceFill([
                'score' => $score, 'scoreInfluence' => $influence, 'scoreFit' => $fit, 'scoreReason' => $reason, 'scoredAt' => $now,
                'status' => $pass ? 'queued' : 'skipped', 'skipReason' => $pass ? null : 'AI score ' . $score . ' (needs ' . $c['scoreMin'] . ').', 'lastError' => null,
            ])->save();
            $done++;
        }

        return $done;
    }
}
