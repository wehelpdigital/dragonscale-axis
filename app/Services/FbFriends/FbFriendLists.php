<?php

namespace App\Services\FbFriends;

use App\Models\FbfBatch;
use App\Models\FbfFriend;
use App\Models\FbfPerson;
use App\Models\FbfScan;
use App\Models\FbfSetting;
use Carbon\Carbon;

/**
 * Facebook > Friend finder, the Friends of friends division (2026-12-20): where its people
 * come from. Both steps are done by the Sharer extension (FbFriends::READ_AGENT):
 *
 *   friend_mine  fw-<scanId>  the admin's own friends list, every MINE_AGAIN_DAYS while a
 *                             batch of this division runs: whose lists can be read
 *   friend_list  fr-<scanId>  one friend's friends list: names, the line under each name
 *                             and the mutual friends
 *
 * Friends the finder made come first (by their AI score), then friends whose line has the
 * batch's topic words, then a random one. Many people hide their list: that is kept, and
 * looked at again after HIDDEN_AGAIN_DAYS. Of a list, the ADD_PER_LIST people closest to
 * the topics are kept; their profiles are read like the other division's (friend_look).
 */
class FbFriendLists
{
    /** The admin's own friends list is read again after this many days. */
    public const MINE_AGAIN_DAYS = 14;

    /** Names read from the admin's own list at most. */
    public const MINE_MAX = 500;

    /** People read from one friend's list at most, and new ones kept. */
    public const LIST_MAX = 120;
    public const ADD_PER_LIST = 40;

    /** A friend's list is read again for the same batch after this many days, while it brings new people. */
    public const LIST_AGAIN_DAYS = 30;

    /** A hidden list is tried again after this many days. */
    public const HIDDEN_AGAIN_DAYS = 90;

    /** Lists tried a day for each one allowed: hidden ones do not use up the day's reads. */
    private const TRIES = 3;

    /** friend_mine or friend_list for a running batch of this division that has few people left ($pool). */
    public static function task(FbfSetting $s, FbfBatch $batch, int $pool, array $c, Carbon $now): array
    {
        $uid = (int) $s->usersId;
        $today = FbfScan::active()->forUser($uid)->whereIn('kind', ['friend', 'mine'])->where('startedAt', '>=', $now->copy()->startOfDay())->get(['kind', 'status', 'peopleSeen']);
        $read = $today->filter(fn ($r) => $r->status === 'scanning' || (int) $r->peopleSeen > 0)->count();
        $full = $read >= $c['listsPerDay'] || $today->count() >= $c['listsPerDay'] * self::TRIES;

        $mineDue = ! $s->myFriendsReadAt || $s->myFriendsReadAt->lte($now->copy()->subDays(self::MINE_AGAIN_DAYS));
        if ($mineDue && ! $today->contains(fn ($r) => $r->kind === 'mine')) { // (once a day, also when it failed)
            return $full ? self::enough($c) : self::mine($s, $batch, $now);
        }

        $friend = self::pick($uid, $batch, $now);
        if (! $friend) {
            if ($pool > 0) {
                return FbFriends::none();
            }
            if ($mineDue) {
                return FbFriends::held(900, 'Your friends list could not be read; it is tried again tomorrow.');
            }
            FbFriends::finish($batch, $now, ($batch->hasGoal() ? 'Read through before the goal' : 'Read through')
                . ': every friends list that can be seen was read. Run it again when you have new friends.');

            return ['task' => null, 'wait' => 60, 'message' => $batch->name . ' is finished: your friends\' lists were read through.'];
        }
        if ($full) {
            return self::enough($c);
        }
        $scan = self::scan($uid, $batch, 'friend', (int) $friend->id, $now);
        FbFriendPace::afterRead($s, $now);

        return [
            'task' => ['id' => 'fr-' . $scan->id, 'type' => 'friend_list', 'url' => self::listUrl($friend), 'name' => (string) ($friend->name ?? ''),
                'max' => self::LIST_MAX, 'scrolls' => random_int(10, 18)],
            'wait' => 60,
            'message' => 'Reading the friends of ' . ($friend->name ?: 'a friend') . ' (' . $batch->name . ')',
        ];
    }

    private static function enough(array $c): array
    {
        return FbFriends::held(900, 'Today\'s friends list reads are done (' . $c['listsPerDay'] . ' a day); more tomorrow.');
    }

    private static function mine(FbfSetting $s, FbfBatch $batch, Carbon $now): array
    {
        $scan = self::scan((int) $s->usersId, $batch, 'mine', null, $now);
        FbFriendPace::afterRead($s, $now);

        return [
            'task' => ['id' => 'fw-' . $scan->id, 'type' => 'friend_mine', 'url' => 'https://www.facebook.com/me/friends', 'name' => '',
                'max' => self::MINE_MAX, 'scrolls' => random_int(45, 65)],
            'wait' => 60,
            'message' => 'Reading your own friends list: whose friends to look at (' . $batch->name . ')',
        ];
    }

    private static function scan(int $uid, FbfBatch $batch, string $kind, ?int $friendId, Carbon $now): FbfScan
    {
        return FbfScan::create(['usersId' => $uid, 'batchId' => $batch->id, 'kind' => $kind, 'friendId' => $friendId, 'status' => 'scanning', 'startedAt' => $now, 'delete_status' => 'active']);
    }

    /** A friend's "All friends" page. */
    public static function listUrl(FbfFriend $f): string
    {
        $url = $f->profileUrl ?: FbFriends::profileUrl($f->fbKey);

        return str_contains($url, 'profile.php') ? $url . '&sk=friends' : rtrim($url, '/') . '/friends';
    }

    /** The friends whose list this batch can still read. */
    private static function readable(int $uid, FbfBatch $batch, Carbon $now)
    {
        $scans = FbfScan::active()->forUser($uid)->where('batchId', $batch->id)->where('kind', 'friend')->whereNotNull('friendId')->orderBy('id')
            ->get(['friendId', 'status', 'startedAt', 'peopleAdded'])->groupBy('friendId');
        $again = $now->copy()->subDays(self::LIST_AGAIN_DAYS);
        $not = $scans->filter(function ($rows) use ($again) {
            $done = $rows->where('status', 'done')->last();

            return $done ? ! ((int) $done->peopleAdded > 0 && $done->startedAt && $done->startedAt->lte($again)) : $rows->where('status', 'failed')->count() >= 2;
        })->keys()->all();

        return FbfFriend::active()->forUser($uid)
            ->where(fn ($q) => $q->whereNull('listState')->orWhere('listState', 'open')
                ->orWhere(fn ($q) => $q->where('listState', 'hidden')->where('listReadAt', '<=', $now->copy()->subDays(self::HIDDEN_AGAIN_DAYS))))
            ->when($not, fn ($q) => $q->whereNotIn('id', $not));
    }

    /** How many friends' lists a batch can still read. */
    public static function left(int $uid, FbfBatch $batch, Carbon $now): int
    {
        return self::readable($uid, $batch, $now)->count();
    }

    /** The next friend whose list to read: made by the finder (best score), then the topic words, then random. */
    private static function pick(int $uid, FbfBatch $batch, Carbon $now): ?FbfFriend
    {
        $words = FbFriendRules::topicWords($batch->topicList());

        return self::readable($uid, $batch, $now)->get(['id', 'fbKey', 'profileUrl', 'name', 'about', 'personId', 'score'])
            ->sortByDesc(fn ($f) => ($f->personId ? 1000000 + 1000 * (int) $f->score : 0) + 10000 * FbFriendRules::hits($f->about, $words)
                + crc32($f->id . '|' . $now->format('Y-m-d')) % 1000)->first();
    }

    // ------------------------------------------------------------------
    // Reports from the extension
    // ------------------------------------------------------------------

    /** How reading a friends list went (friend_mine, friend_list). */
    public static function report(FbfSetting $s, FbfScan $scan, bool $ok, string $code, string $said, array $result, Carbon $now): string
    {
        $friend = $scan->friendId ? FbfFriend::forUser($s->usersId)->find($scan->friendId) : null;
        if (! $ok) {
            $words = FbFriends::failText($code, $said, 'The friends list could not be read');
            $scan->forceFill(['status' => 'failed', 'finishedAt' => $now, 'error' => $words])->save();
            if ($friend && $code === 'profile_missing') {
                $friend->forceFill(['listState' => 'missing', 'listReadAt' => $now])->save();
            }

            return $words;
        }
        $rows = self::rows($result, $s);

        return $scan->kind === 'mine' ? self::reportMine($s, $scan, $rows, $now) : self::reportList($s, $scan, $friend, $rows, ! empty($result['hidden']), $now);
    }

    /** The people of a list as reported, each once, the admin left out. */
    private static function rows(array $result, FbfSetting $s): array
    {
        $out = [];
        foreach (array_slice((array) ($result['people'] ?? []), 0, self::MINE_MAX + 100) as $row) {
            $key = is_array($row) ? FbFriends::keyOf((string) ($row['url'] ?? '')) : null;
            if (! $key || $key === $s->selfKey || isset($out[$key])) {
                continue;
            }
            $mutual = $row['mutual'] ?? null;
            $out[$key] = [
                'key' => $key,
                'name' => mb_substr(trim((string) ($row['name'] ?? '')), 0, 190) ?: null,
                'about' => mb_substr(trim((string) ($row['text'] ?? '')), 0, 300) ?: null,
                'mutual' => is_numeric($mutual) ? max(0, min(5000, (int) $mutual)) : null,
                'friend' => ! empty($row['friend']),
            ];
        }

        return array_values($out);
    }

    private static function reportMine(FbfSetting $s, FbfScan $scan, array $rows, Carbon $now): string
    {
        $uid = (int) $s->usersId;
        if (! $rows) {
            $scan->forceFill(['status' => 'failed', 'finishedAt' => $now, 'error' => 'Your friends list showed nobody.'])->save();

            return 'Your friends list showed nobody; tried again tomorrow.';
        }
        $new = 0;
        foreach (array_chunk($rows, 200) as $few) {
            $have = FbfFriend::forUser($uid)->whereIn('fbKey', array_column($few, 'key'))->get()->keyBy('fbKey');
            foreach ($few as $r) {
                $new += self::keep($uid, $r['key'], ['name' => $r['name'], 'about' => $r['about']], $now, $have[$r['key']] ?? null) ? 1 : 0;
            }
        }
        $scan->forceFill(['status' => 'done', 'finishedAt' => $now, 'peopleSeen' => count($rows), 'peopleAdded' => $new])->save();
        $s->forceFill(['myFriendsReadAt' => $now])->save();
        self::alreadyFriends($uid, array_column($rows, 'key'), $now);

        return 'Read your friends list: ' . number_format(count($rows)) . ' friends, ' . number_format($new) . ' new here.';
    }

    private static function reportList(FbfSetting $s, FbfScan $scan, ?FbfFriend $friend, array $rows, bool $hidden, Carbon $now): string
    {
        $uid = (int) $s->usersId;
        $whose = $friend && $friend->name ? $friend->name : 'a friend';
        if ($friend) {
            $friend->forceFill(['listState' => $rows ? 'open' : 'hidden', 'listReadAt' => $now, 'listPeople' => (int) $friend->listPeople + count($rows)])->save();
        }
        if (! $rows) {
            $scan->forceFill(['status' => 'done', 'finishedAt' => $now, 'error' => $hidden ? 'Their friends list is hidden.' : 'Their friends list showed nobody.'])->save();

            return 'The friends list of ' . $whose . ($hidden ? ' is hidden.' : ' showed nobody.');
        }
        $batch = FbfBatch::active()->forUser($uid)->find($scan->batchId);
        $c = FbFriendPace::cfg($s);
        $words = FbFriendRules::topicWords($batch ? $batch->topicList() : []);
        $keys = array_column($rows, 'key');
        $mine = array_flip(FbfFriend::active()->forUser($uid)->whereIn('fbKey', $keys)->pluck('fbKey')->all());
        $have = FbfPerson::forUser($uid)->with('batch')->whereIn('fbKey', $keys)->get()->keyBy('fbKey');
        // a friend of both: one of the admin's own friends, whose list can be read too
        $friends = array_values(array_filter($rows, fn ($r) => $r['friend'] && ! isset($mine[$r['key']])));
        foreach ($friends as $r) {
            self::keep($uid, $r['key'], ['name' => $r['name'], 'about' => $r['about']], $now);
        }
        self::alreadyFriends($uid, array_column($friends, 'key'), $now);

        $strangers = array_map(fn ($r) => $r + ['hint' => FbFriendRules::hint($r['about'], $r['mutual'], $words)],
            array_values(array_filter($rows, fn ($r) => ! $r['friend'] && ! isset($mine[$r['key']]))));
        usort($strangers, fn ($a, $b) => $b['hint'] <=> $a['hint']);
        $added = 0;
        foreach ($strangers as $r) {
            if ($added >= self::ADD_PER_LIST) {
                break;
            }
            $via = ['friendId' => $scan->friendId, 'mutualFriends' => $r['mutual'], 'hint' => $r['hint'], 'seenAt' => $now, 'seenText' => $r['about']];
            $p = $have[$r['key']] ?? null;
            if ($p) {
                $added += FbFriendRules::adopt($p, $batch, $c, $now, $via) ? 1 : 0;
                continue;
            }
            FbfPerson::create($via + ['usersId' => $uid, 'batchId' => $scan->batchId, 'fbKey' => $r['key'], 'profileUrl' => FbFriends::profileUrl($r['key']), 'name' => $r['name'],
                'postsSeen' => 0, 'commentsSeen' => 0, 'status' => 'found', 'delete_status' => 'active']);
            $added++;
        }
        $scan->forceFill(['status' => 'done', 'finishedAt' => $now, 'peopleSeen' => count($rows), 'peopleAdded' => $added])->save();

        return 'Read the friends of ' . $whose . ': ' . number_format(count($rows)) . ' people, ' . $added . ' new to look at.';
    }

    /** One of the admin's friends, kept once. True when they are new here. */
    public static function keep(int $uid, string $key, array $fill, Carbon $now, ?FbfFriend $f = null): bool
    {
        $f = $f ?: FbfFriend::forUser($uid)->where('fbKey', $key)->first();
        $fill = array_filter($fill, fn ($v) => $v !== null) + ['seenAt' => $now, 'delete_status' => 'active'];
        if ($f) {
            $f->forceFill($fill)->save();

            return false;
        }
        FbfFriend::create($fill + ['usersId' => $uid, 'fbKey' => $key, 'profileUrl' => FbFriends::profileUrl($key)]);

        return true;
    }

    /** Someone who accepted a request of the finder: their list can be read next. */
    public static function made(FbfPerson $p, Carbon $now): void
    {
        self::keep((int) $p->usersId, (string) $p->fbKey, ['name' => $p->name, 'about' => $p->work ?: $p->category, 'personId' => $p->id, 'score' => $p->score], $now);
    }

    /** People of the finder who are the admin's friends: never asked; a request waiting for an answer is checked now. */
    private static function alreadyFriends(int $uid, array $keys, Carbon $now): void
    {
        foreach (array_chunk($keys, 200) as $few) {
            $of = fn (array $statuses) => FbfPerson::active()->forUser($uid)->whereIn('fbKey', $few)->whereIn('status', $statuses);
            $of(['found', 'looked', 'queued'])->update(['status' => 'skipped', 'skipCode' => 'relation', 'skipReason' => 'Already your friend.', 'relation' => 'friends']);
            $of(['requested', 'unsure'])->update(['nextCheckAt' => $now]);
        }
    }
}
