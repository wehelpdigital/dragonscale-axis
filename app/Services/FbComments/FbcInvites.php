<?php

namespace App\Services\FbComments;

use App\Models\FbcInvite;
use App\Models\FbcSetting;
use App\Models\FbfSetting;
use App\Services\FbFriends\FbFriendPace;
use Carbon\Carbon;
use Illuminate\Support\Facades\Schema;

/**
 * Facebook > Invite people (2026-12-29). The user: "auto automate this process to send
 * invitation and add friends in - https://www.facebook.com/professional_dashboard/invite_people
 * and make sure ai decides when to avoid being flagged".
 *
 * A visit (iv-<usersId>, fi_invite in comments.js) opens the professional dashboard's Invite
 * people page and presses Invite for a few people shown there (task.max), and Add friend for
 * fewer (task.friends), a person's pause between each, never "Invite all". The day's number,
 * the visits' spacing and the spells of the day come from the day's plan (FbcPace); the friend
 * requests are counted with the Friend finder's for the account's day (FbFriendPace::sentToday,
 * its HARD_MAX) and stop while the Friend finder is paused after a limit. Facebook can still
 * restrict the account.
 */
final class FbcInvites
{
    public const URL = 'https://www.facebook.com/professional_dashboard/invite_people/';

    /** Friend requests one visit sends at most. */
    public const FRIENDS_PER_VISIT = 2;

    /** People pressed before, sent to the extension to leave alone (the newest). */
    public const SKIP = 400;

    /** Friend requests the account may still send today (this page's and the Friend finder's together). */
    public static function friendsLeft(int $uid, array $c, array $plan, Carbon $now): int
    {
        if (! $c['addFriends'] || (int) $plan['friends'] <= 0) {
            return 0;
        }
        $mine = FbcPace::invitesToday($uid, $now, 'friend');
        $left = (int) $plan['friends'] - $mine;
        if (class_exists(FbFriendPace::class) && Schema::hasTable('fbf_settings')) {
            try {
                $fs = FbfSetting::where('usersId', $uid)->first();
                // the Friend finder saw a limit: no friend requests from here either
                if ($fs && $fs->pausedUntil && $fs->pausedUntil->gt($now)) {
                    return 0;
                }
                $left = min($left, FbFriendPace::HARD_MAX - FbFriendPace::sentToday($uid, $now));
            } catch (\Throwable $e) {
                // the Friend finder's count could not be read: this page's own number holds
            }
        }

        return max(0, $left);
    }

    /** The next visit to Invite people, when the day's plan lets one go now. */
    public static function task(int $uid, array $c, FbcSetting $row, array $plan, Carbon $now): array
    {
        if (! $c['invites']) {
            return ['task' => null, 'wait' => 900, 'message' => null];
        }
        $invitesLeft = max(0, (int) $plan['invites'] - FbcPace::invitesToday($uid, $now));
        $friends = self::friendsLeft($uid, $c, $plan, $now);
        if ($invitesLeft <= 0 && $friends <= 0) {
            return FbComments::held(900, 'Today\'s invites are done (' . (int) $plan['invites'] . ' in the day\'s plan); more tomorrow.');
        }
        $when = FbcPace::inviteAt($row, $c, $plan, $now, $friends > 0);
        if ($when === null) {
            return FbComments::held(900, 'No more visits to Invite people today (the day\'s plan); more tomorrow.');
        }
        if ($when->gt($now)) {
            return FbComments::held((int) $now->diffInSeconds($when), 'Next visit to Invite people around ' . $when->copy()->timezone('Asia/Manila')->format('g:i A') . ' (the day\'s pace).');
        }
        $row->forceFill(['inviteStepAt' => $now])->save();
        $skip = FbcInvite::active()->forUser($uid)->whereNotNull('personKey')->orderByDesc('id')->limit(self::SKIP)->pluck('personKey')->unique()->values()->all();
        $max = min((int) $plan['perVisit'], $invitesLeft);

        return ['task' => [
            'id' => 'iv-' . $uid,
            'type' => 'fi_invite',
            'url' => self::URL,
            'max' => $max,
            'friends' => min(self::FRIENDS_PER_VISIT, $friends),
            'skip' => $skip,
        ], 'wait' => 60, 'message' => 'Inviting a few people from your professional dashboard.'];
    }

    /** How a visit went: the people pressed kept, the next visit planned. */
    public static function report(FbcSetting $row, bool $ok, string $code, string $said, array $result, Carbon $now): string
    {
        $uid = (int) $row->usersId;
        $c = FbComments::settings($uid);
        $plan = FbcPace::today($row, $c, $now);
        $row->forceFill(['inviteStepAt' => null, 'lastInviteAt' => $now])->save();
        $counts = ['invite' => 0, 'friend' => 0, 'already' => 0];
        foreach (array_slice(array_values(array_filter((array) ($result['items'] ?? []), 'is_array')), 0, 30) as $x) {
            $kind = ($x['kind'] ?? '') === 'friend' ? 'friend' : 'invite';
            $state = in_array($x['state'] ?? '', ['done', 'already', 'failed'], true) ? $x['state'] : 'done';
            $name = mb_substr(trim((string) ($x['name'] ?? '')), 0, 190);
            $key = mb_substr(trim((string) ($x['key'] ?? '')), 0, 80) ?: null;
            if ($name === '' && ! $key) {
                continue;
            }
            FbcInvite::create(['usersId' => $uid, 'personKey' => $key ?? 'n:' . substr(sha1(mb_strtolower($name)), 0, 30), 'name' => $name ?: null, 'url' => FbComments::fbUrl($x['url'] ?? null),
                'kind' => $kind, 'state' => $state, 'doneAt' => $now, 'delete_status' => 'active']);
            if ($state === 'done') {
                $counts[$kind]++;
            } elseif ($state === 'already') {
                $counts['already']++;
            }
        }
        $nobody = $ok && ! empty($result['nobody']);
        FbcPace::afterVisit($row, $plan, $now, $nobody || ! $ok);
        if (! $ok) {
            $note = $said !== '' ? $said : 'Invite people could not be done' . ($code !== '' ? ' (' . $code . ')' : '') . '.';
            if ($counts['invite'] || $counts['friend']) {
                $note .= ' (' . $counts['invite'] . ' invited, ' . $counts['friend'] . ' friend requests before it stopped.)';
            }
            $row->forceFill(['lastInviteNote' => mb_substr($note, 0, 500)])->save();
            FbComments::log($uid, $code === 'fb_limit' ? 'limit' : 'error', 'Invite people: ' . $note);

            return $note;
        }
        $note = $nobody ? 'Nobody to invite was shown on the page; it is looked at again in a few hours.'
            : $counts['invite'] . ' invited' . ($counts['friend'] ? ', ' . $counts['friend'] . ' friend request' . ($counts['friend'] === 1 ? '' : 's') . ' sent' : '')
                . ($counts['already'] ? ' (' . $counts['already'] . ' had been invited already)' : '') . '.';
        $row->forceFill(['lastInviteNote' => $note])->save();
        FbComments::log($uid, 'invite', 'Invite people: ' . $note);

        return 'Invite people: ' . $note;
    }
}
