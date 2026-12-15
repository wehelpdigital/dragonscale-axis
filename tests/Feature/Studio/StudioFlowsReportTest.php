<?php

namespace Tests\Feature\Studio;

use App\Models\StudioAccount;
use App\Models\StudioAccountStat;
use App\Models\StudioBrand;
use App\Models\StudioFbGroup;
use App\Models\StudioGroupShare;
use App\Models\StudioLinkClick;
use App\Models\StudioPost;
use App\Models\StudioPostTarget;
use App\Models\StudioProfileShare;
use App\Models\StudioShortLink;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * 2026-12-15: "for the flows have another tab to have better reporting with
 * graphics to make it easier for the results so far to see". Studio > Flows >
 * Reports reads one JSON answer (studio-flows.report): KPI numbers, what went
 * out each day by place, clicks, followers, and the per place / company /
 * post / group / hour / kind-of-post lists, for the admin's own rows only.
 *
 * Time is frozen at 2026-11-25 10:00 Manila (StudioTestCase::NOW), so
 * "30 days" is Oct 27 – Nov 25 and "7 days" is Nov 19 – Nov 25.
 */
class StudioFlowsReportTest extends StudioTestCase
{
    private function day(string $date, string $time = '10:00:00'): Carbon
    {
        return Carbon::parse($date . ' ' . $time, 'Asia/Manila');
    }

    private function makePost(User $u, StudioBrand $b, array $over = []): StudioPost
    {
        return StudioPost::create(array_merge(['usersId' => $u->id, 'brandId' => $b->id, 'caption' => 'A post ' . Str::random(4), 'status' => 'published',
            'delete_status' => 'active'], $over));
    }

    private function target(StudioPost $p, StudioAccount $acc, string $status, ?Carbon $at, array $over = []): StudioPostTarget
    {
        $t = StudioPostTarget::create(array_merge(['postId' => $p->id, 'accountId' => $acc->id, 'platform' => $acc->platform, 'status' => $status,
            'publishedAt' => $status === 'published' ? $at : null, 'delete_status' => 'active'], $over));
        if ($status === 'failed' && $at) {
            DB::table('studio_post_targets')->where('id', $t->id)->update(['updated_at' => $at->format('Y-m-d H:i:s')]);
        }

        return $t;
    }

    private function link(User $u, StudioBrand $b, string $channel, array $over = []): StudioShortLink
    {
        return StudioShortLink::create(array_merge(['code' => Str::random(8), 'usersId' => $u->id, 'brandId' => $b->id, 'channel' => $channel,
            'originalUrl' => 'https://anee.io/plan', 'targetUrl' => 'https://anee.io/plan', 'delete_status' => 'active'], $over));
    }

    /** $n people clicks (the first $unique unique) and $bots previewer hits, all at $at. */
    private function clicks(StudioShortLink $l, int $n, int $unique, Carbon $at, int $bots = 0): void
    {
        for ($i = 0; $i < $n + $bots; $i++) {
            StudioLinkClick::create(['linkId' => $l->id, 'clickedAt' => $at, 'ipHash' => hash('sha256', $l->id . '-' . $i . '-' . $at->timestamp),
                'device' => 'mobile', 'isBot' => $i >= $n, 'isUnique' => $i < $unique]);
        }
    }

    private function stat(StudioAccount $a, string $date, int $followers, array $over = []): void
    {
        StudioAccountStat::create(array_merge(['usersId' => $this->admin()->id, 'accountId' => $a->id, 'brandId' => $a->brandId, 'platform' => $a->platform,
            'statDate' => $date, 'followers' => $followers, 'readAt' => $this->day($date, '06:10:00'), 'delete_status' => 'active'], $over));
    }

    private function report(array $query = [], ?User $as = null): array
    {
        return $this->actingAs($as ?? $this->admin())->getJson(route('studio-flows.report', $query))
            ->assertOk()->assertJsonPath('success', true)->json('data');
    }

    private function bucket(array $data, string $date): int
    {
        foreach ($data['buckets'] as $i => $b) {
            if ($b['key'] === $date) {
                return $i;
            }
        }
        $this->fail('No bucket for ' . $date);
    }

    /**
     * A mixed month for anee.io (and one post of John Tugare's): posts live on
     * Facebook and Instagram, a failed one, a deleted one, group and profile
     * shares in every state, tracked links with people and bot clicks, and
     * the anee.io Page's followers and daily numbers.
     */
    private function seedMonth(User $u): array
    {
        $anee = $this->brand('aneeio');
        $jt = $this->brand('johntugare');
        $fb = $this->account('facebook', ['brandId' => $anee->id, 'name' => 'anee.io Page']);
        $ig = $this->account('instagram', ['brandId' => $anee->id, 'name' => 'anee.io IG', 'externalId' => 'ig-1']);
        $jtFb = $this->account('facebook', ['brandId' => $jt->id, 'name' => 'JT Page', 'externalId' => 'fb-jt']);

        $video = $this->media('video');
        $photo = $this->media('image');

        $p1 = $this->makePost($u, $anee, ['caption' => 'How to plan your rice crop', 'mediaId' => $video->id, 'publishedAt' => $this->day('2026-11-23')]);
        $t1 = $this->target($p1, $fb, 'published', $this->day('2026-11-23', '08:00:00'));
        $this->target($p1, $ig, 'published', $this->day('2026-11-23', '08:05:00'));
        $p2 = $this->makePost($u, $anee, ['mediaId' => $photo->id, 'publishedAt' => $this->day('2026-11-15')]);
        $t2 = $this->target($p2, $fb, 'published', $this->day('2026-11-15'));
        $p3 = $this->makePost($u, $anee, ['status' => 'failed']);
        $this->target($p3, $fb, 'failed', $this->day('2026-11-24'), ['lastError' => 'The Page token expired.']);
        $p4 = $this->makePost($u, $jt, ['caption' => 'Words only', 'publishedAt' => $this->day('2026-11-22')]);
        $t4 = $this->target($p4, $jtFb, 'published', $this->day('2026-11-22'));
        $p5 = $this->makePost($u, $anee, ['publishedAt' => $this->day('2026-10-16')]);
        $this->target($p5, $fb, 'published', $this->day('2026-10-16'));               // only in "All"
        $gone = $this->makePost($u, $anee, ['delete_status' => 'deleted']);
        $this->target($gone, $fb, 'published', $this->day('2026-11-24'));             // a deleted post: left out
        $p7 = $this->makePost($u, $anee);
        $this->target($p7, $fb, 'published', $this->day('2026-11-24'), ['delete_status' => 'deleted']); // a deleted target: left out
        $later = $this->makePost($u, $anee, ['status' => 'scheduled', 'scheduledAt' => $this->day('2026-11-26')]);
        $this->target($later, $fb, 'scheduled', null);                                 // not out yet: left out

        $g1 = StudioFbGroup::create(['usersId' => $u->id, 'brandId' => $anee->id, 'name' => 'Farmers PH', 'url' => 'https://www.facebook.com/groups/farmersph/',
            'fbGroupId' => 'farmersph', 'status' => 'active', 'membership' => 'member', 'delete_status' => 'active']);
        $gDel = StudioFbGroup::create(['usersId' => $u->id, 'brandId' => $anee->id, 'name' => 'Old group', 'url' => 'https://www.facebook.com/groups/old/',
            'fbGroupId' => 'old', 'status' => 'active', 'membership' => 'member', 'delete_status' => 'deleted']);
        $share = fn (StudioFbGroup $g, string $status, array $over) => StudioGroupShare::create(array_merge(['usersId' => $u->id, 'brandId' => $anee->id,
            'groupId' => $g->id, 'postId' => $p1->id, 'targetId' => $t1->id, 'postUrl' => 'https://www.facebook.com/1', 'text' => 'Hi group', 'status' => $status,
            'delete_status' => 'active'], $over));
        $gs1 = $share($g1, 'published', ['sharedAt' => $this->day('2026-11-23', '09:00:00'), 'publishedAt' => $this->day('2026-11-23', '09:30:00')]);
        $share($g1, 'pending', ['sharedAt' => $this->day('2026-11-24')]);
        $share($g1, 'declined', ['sharedAt' => $this->day('2026-11-22')]);
        $failedShare = $share($g1, 'failed', []);
        DB::table('studio_group_shares')->where('id', $failedShare->id)->update(['updated_at' => '2026-11-24 12:00:00']);
        $share($gDel, 'published', ['sharedAt' => $this->day('2026-11-23'), 'publishedAt' => $this->day('2026-11-23')]); // a deleted group: left out

        StudioProfileShare::create(['usersId' => $u->id, 'postId' => $p1->id, 'targetId' => $t1->id, 'brandId' => $anee->id, 'postUrl' => 'https://www.facebook.com/1',
            'caption' => 'Proud of this', 'status' => 'shared', 'sharedAt' => $this->day('2026-11-24', '11:00:00'), 'delete_status' => 'active']);
        $pf = StudioProfileShare::create(['usersId' => $u->id, 'postId' => $p2->id, 'targetId' => $t2->id, 'brandId' => $anee->id, 'postUrl' => 'https://www.facebook.com/2',
            'caption' => 'Look', 'status' => 'failed', 'delete_status' => 'active']);
        DB::table('studio_profile_shares')->where('id', $pf->id)->update(['updated_at' => '2026-11-24 12:00:00']);

        $this->clicks($this->link($u, $anee, 'facebook', ['postId' => $p1->id, 'targetId' => $t1->id]), 3, 2, $this->day('2026-11-24', '14:20:00'), 1);
        $this->clicks($this->link($u, $anee, 'group', ['postId' => $p1->id, 'groupShareId' => $gs1->id]), 2, 2, $this->day('2026-11-23', '09:40:00'));
        $this->clicks($this->link($u, $jt, 'facebook', ['postId' => $p4->id, 'targetId' => $t4->id]), 1, 1, $this->day('2026-11-23', '21:05:00'));
        $this->clicks($this->link($u, $anee, 'facebook', ['postId' => $p1->id, 'delete_status' => 'deleted']), 4, 4, $this->day('2026-11-24')); // a deleted link: left out
        $this->clicks($this->link($u, $anee, 'facebook', ['postId' => $p1->id]), 2, 2, $this->day('2026-09-01'));                       // long before: only in "All"

        $this->stat($fb, '2026-10-01', 90);
        $this->stat($fb, '2026-11-10', 100);
        $this->stat($fb, '2026-11-20', 110);
        $this->stat($fb, '2026-11-25', 120, ['insightsDate' => '2026-11-24', 'dayViews' => 50, 'dayEngagements' => 5]);

        return compact('anee', 'jt', 'fb', 'ig', 'p1', 'p2', 'p4', 'g1');
    }

    public function test_thirty_days_add_up_for_a_mixed_month(): void
    {
        $u = $this->admin();
        $s = $this->seedMonth($u);
        $d = $this->report(['days' => 30]);

        $this->assertSame('2026-10-27', $d['range']['from']);
        $this->assertSame('2026-11-25', $d['range']['to']);
        $this->assertSame('day', $d['range']['bucket']);
        $this->assertCount(30, $d['buckets']);

        $k = $d['kpis'];
        $this->assertSame(4, $k['published']['n']);              // p1 on Facebook and Instagram, p2, p4
        $this->assertSame(3, $k['published']['posts']);
        $this->assertSame(1, $k['groups']['n']);
        $this->assertSame(1, $k['groups']['waiting']);
        $this->assertSame(1, $k['groups']['declined']);
        $this->assertSame(1, $k['profile']['n']);
        $this->assertSame(6, $k['clicks']['n']);                  // 3 + 2 + 1, no bots, no deleted link
        $this->assertSame(5, $k['clicks']['unique']);
        $this->assertSame(['n' => 3, 'posts' => 1, 'shares' => 2], array_intersect_key($k['failed'], array_flip(['n', 'posts', 'shares'])));
        $this->assertSame(['gained' => 30, 'now' => 120, 'pages' => 1], $k['followers']); // from the Oct 1 read before the range
        $this->assertSame(50, $k['views']['n']);
        $this->assertSame(5, $k['engagements']['n']);

        // what went out each day, by place
        $out = collect($d['out'])->keyBy('key');
        $this->assertSame(['facebook', 'group', 'profile', 'instagram'], $out->keys()->all()); // the fixed place order
        $this->assertSame(1, $out['facebook']['data'][$this->bucket($d, '2026-11-23')]);
        $this->assertSame(1, $out['facebook']['data'][$this->bucket($d, '2026-11-22')]);
        $this->assertSame(1, $out['facebook']['data'][$this->bucket($d, '2026-11-15')]);
        $this->assertSame(0, $out['facebook']['data'][$this->bucket($d, '2026-11-24')]); // the deleted post and target
        $this->assertSame(3, array_sum($out['facebook']['data']));
        $this->assertSame(1, $out['instagram']['data'][$this->bucket($d, '2026-11-23')]);
        $this->assertSame(1, $out['group']['data'][$this->bucket($d, '2026-11-23')]);
        $this->assertSame(1, $out['profile']['data'][$this->bucket($d, '2026-11-24')]);
        $this->assertSame(3, $d['clicks']['n'][$this->bucket($d, '2026-11-24')]);
        $this->assertSame(3, $d['clicks']['n'][$this->bucket($d, '2026-11-23')]);
        $this->assertSame(3, $k['failed']['spark'][$this->bucket($d, '2026-11-24')]); // the post, the group share and the profile share

        // per place and per company
        $place = collect($d['byPlace'])->keyBy('key');
        $this->assertSame(['facebook', 'group', 'profile', 'instagram'], $place->keys()->all());
        $this->assertSame(['published' => 3, 'failed' => 1, 'clicks' => 4], array_intersect_key($place['facebook'], array_flip(['published', 'failed', 'clicks'])));
        $this->assertSame(['published' => 1, 'failed' => 1, 'clicks' => 2], array_intersect_key($place['group'], array_flip(['published', 'failed', 'clicks'])));
        $this->assertSame(['published' => 1, 'failed' => 1, 'clicks' => 0], array_intersect_key($place['profile'], array_flip(['published', 'failed', 'clicks'])));
        $this->assertSame(['published' => 1, 'failed' => 0, 'clicks' => 0], array_intersect_key($place['instagram'], array_flip(['published', 'failed', 'clicks'])));
        $this->assertSame('Facebook groups', $place['group']['label']);
        $company = collect($d['byCompany'])->keyBy('id');
        $this->assertSame([$s['anee']->id, $s['jt']->id], $company->keys()->all()); // the companies' own order
        $this->assertSame(['published' => 5, 'failed' => 3, 'clicks' => 5], array_intersect_key($company[$s['anee']->id], array_flip(['published', 'failed', 'clicks'])));
        $this->assertSame(['published' => 1, 'failed' => 0, 'clicks' => 1], array_intersect_key($company[$s['jt']->id], array_flip(['published', 'failed', 'clicks'])));

        // the ranked lists, the hours, the kinds of post
        $this->assertSame([[$s['p1']->id, 5], [$s['p4']->id, 1]], array_map(fn ($r) => [$r['id'], $r['clicks']], $d['topPosts']['list']));
        $this->assertSame('How to plan your rice crop', $d['topPosts']['list'][0]['label']);
        $this->assertSame('anee.io', $d['topPosts']['list'][0]['company']);
        $this->assertSame(0, $d['topPosts']['other']['clicks']);
        $this->assertSame([['id' => $s['g1']->id, 'label' => 'Farmers PH', 'clicks' => 2]], $d['topGroups']['list']);
        $this->assertSame(3, $d['hours'][14]);
        $this->assertSame(2, $d['hours'][9]);
        $this->assertSame(1, $d['hours'][21]);
        $this->assertSame(6, array_sum($d['hours']));
        $types = collect($d['types'])->keyBy('key');
        $this->assertSame(['posts' => 1, 'clicks' => 5], array_intersect_key($types['video'], array_flip(['posts', 'clicks'])));
        $this->assertSame(['posts' => 1, 'clicks' => 0], array_intersect_key($types['photo'], array_flip(['posts', 'clicks'])));
        $this->assertSame(['posts' => 1, 'clicks' => 1], array_intersect_key($types['words'], array_flip(['posts', 'clicks'])));
        $this->assertFalse($types->has('carousel'));

        // followers per company: anee.io from its Oct 1 read (90), each day keeps the last read
        $this->assertSame('company', $d['followers']['by']);
        $this->assertCount(1, $d['followers']['list']);
        $line = $d['followers']['list'][0];
        $this->assertSame('anee.io', $line['label']);
        $this->assertSame('b' . $s['anee']->id, $line['colorKey']);
        $this->assertSame(0, $line['gained'][0]);                                    // Oct 27: still 90
        $this->assertSame(10, $line['gained'][$this->bucket($d, '2026-11-10')]);
        $this->assertSame(10, $line['gained'][$this->bucket($d, '2026-11-19')]);
        $this->assertSame(20, $line['gained'][$this->bucket($d, '2026-11-20')]);
        $this->assertSame(30, $line['gained'][$this->bucket($d, '2026-11-25')]);
        $this->assertSame(120, $line['total'][$this->bucket($d, '2026-11-25')]);
        $this->assertSame(50, $k['views']['spark'][$this->bucket($d, '2026-11-24')]);
    }

    public function test_seven_days_and_all(): void
    {
        $u = $this->admin();
        $this->seedMonth($u);

        $week = $this->report(['days' => 7]);
        $this->assertSame('2026-11-19', $week['range']['from']);
        $this->assertCount(7, $week['buckets']);
        $this->assertSame(3, $week['kpis']['published']['n']);                    // p2 (Nov 15) is out
        $this->assertSame(6, $week['kpis']['clicks']['n']);
        $this->assertSame(20, $week['kpis']['followers']['gained']);                // from the Nov 10 read (100)

        $all = $this->report(['days' => 0]);
        $this->assertSame(0, $all['range']['days']);
        $this->assertSame('2026-09-01', $all['range']['from']);                     // the first result: an old click
        $this->assertSame('day', $all['range']['bucket']);                          // 86 days: still by day
        $this->assertFalse($all['range']['capped']);
        $this->assertSame(5, $all['kpis']['published']['n']);                      // + p5 (Oct 16)
        $this->assertSame(8, $all['kpis']['clicks']['n']);                          // + the Sep 1 clicks

        // "All" past 90 days goes by week, past a year it is capped
        $old = $this->link($u, $this->brand('aneeio'), 'facebook');
        $this->clicks($old, 1, 1, $this->day('2025-06-01'));
        $capped = $this->report(['days' => 0]);
        $this->assertTrue($capped['range']['capped']);
        $this->assertSame('week', $capped['range']['bucket']);
        $this->assertSame('2025-11-26', $capped['range']['from']);                  // 365 days, today included
        $this->assertSame(8, $capped['kpis']['clicks']['n']);                       // the 2025 click is past the cap
        $this->assertLessThanOrEqual(54, count($capped['buckets']));
        $this->assertSame(8, array_sum($capped['clicks']['n']));                    // the weeks add up to the days
    }

    public function test_company_and_platform_filters(): void
    {
        $u = $this->admin();
        $s = $this->seedMonth($u);

        $jt = $this->report(['days' => 30, 'brand' => $s['jt']->id]);
        $this->assertSame($s['jt']->id, $jt['filters']['brand']);
        $this->assertSame(1, $jt['kpis']['published']['n']);
        $this->assertSame(1, $jt['kpis']['clicks']['n']);
        $this->assertSame(0, $jt['kpis']['groups']['n']);
        $this->assertSame(0, $jt['kpis']['failed']['n']);
        $this->assertNull($jt['kpis']['followers']);                                 // John Tugare's page has no reads
        $this->assertSame([$s['jt']->id], array_column($jt['byCompany'], 'id'));
        $this->assertSame([$s['p4']->id], array_column($jt['topPosts']['list'], 'id'));

        $anee = $this->report(['days' => 30, 'brand' => $s['anee']->id]);
        $this->assertSame('page', $anee['followers']['by']);                          // one company: a line per page
        $this->assertSame('anee.io Page · Facebook Page', $anee['followers']['list'][0]['label']);
        $this->assertSame('facebook', $anee['followers']['list'][0]['colorKey']);
        $this->assertSame(3, $anee['kpis']['published']['n']);

        $ig = $this->report(['days' => 30, 'platform' => 'instagram']);
        $this->assertSame(1, $ig['kpis']['published']['n']);
        $this->assertSame(0, $ig['kpis']['clicks']['n']);
        $this->assertSame(0, $ig['kpis']['groups']['n']);
        $this->assertSame(0, $ig['kpis']['profile']['n']);
        $this->assertSame(0, $ig['kpis']['failed']['n']);
        $this->assertNull($ig['kpis']['followers']);                                  // the Instagram account has no reads
        $this->assertSame(['instagram'], array_column($ig['out'], 'key'));

        $groups = $this->report(['days' => 30, 'platform' => 'group']);
        $this->assertSame(0, $groups['kpis']['published']['n']);
        $this->assertSame(1, $groups['kpis']['groups']['n']);
        $this->assertSame(2, $groups['kpis']['clicks']['n']);
        $this->assertSame(['n' => 1, 'posts' => 0, 'shares' => 1], array_intersect_key($groups['kpis']['failed'], array_flip(['n', 'posts', 'shares'])));
        $this->assertNull($groups['kpis']['followers']);                              // groups have no followers here
        $this->assertSame(['group'], array_column($groups['byPlace'], 'key'));

        $fb = $this->report(['days' => 30, 'platform' => 'facebook', 'brand' => $s['anee']->id]);
        $this->assertSame(2, $fb['kpis']['published']['n']);                          // p1 and p2 on the anee.io Page
        $this->assertSame(3, $fb['kpis']['clicks']['n']);
        $this->assertSame(30, $fb['kpis']['followers']['gained']);
    }

    public function test_another_admins_rows_stay_out(): void
    {
        $u = $this->admin();
        $s = $this->seedMonth($u);
        $other = $this->admin('other@example.test');
        $acc = $s['fb'];
        $p = $this->makePost($other, $s['anee'], ['publishedAt' => $this->day('2026-11-24')]);
        $t = $this->target($p, $acc, 'published', $this->day('2026-11-24'));
        $this->target($this->makePost($other, $s['anee']), $acc, 'failed', $this->day('2026-11-24'));
        StudioGroupShare::create(['usersId' => $other->id, 'brandId' => $s['anee']->id, 'groupId' => $s['g1']->id, 'postId' => $p->id, 'postUrl' => 'https://www.facebook.com/9',
            'text' => 'Theirs', 'status' => 'published', 'sharedAt' => $this->day('2026-11-24'), 'publishedAt' => $this->day('2026-11-24'), 'delete_status' => 'active']);
        StudioProfileShare::create(['usersId' => $other->id, 'postId' => $p->id, 'targetId' => $t->id, 'brandId' => $s['anee']->id, 'postUrl' => 'https://www.facebook.com/9',
            'caption' => 'Theirs', 'status' => 'shared', 'sharedAt' => $this->day('2026-11-24'), 'delete_status' => 'active']);
        $this->clicks($this->link($other, $s['anee'], 'facebook', ['postId' => $p->id, 'targetId' => $t->id]), 7, 7, $this->day('2026-11-24'));

        $mine = $this->report(['days' => 30]);
        $this->assertSame(4, $mine['kpis']['published']['n']);
        $this->assertSame(1, $mine['kpis']['groups']['n']);
        $this->assertSame(1, $mine['kpis']['profile']['n']);
        $this->assertSame(6, $mine['kpis']['clicks']['n']);
        $this->assertSame(3, $mine['kpis']['failed']['n']);
        $this->assertNotContains($p->id, array_column($mine['topPosts']['list'], 'id'));

        $theirs = $this->report(['days' => 30], $other);
        $this->assertSame(1, $theirs['kpis']['published']['n']);
        $this->assertSame(1, $theirs['kpis']['groups']['n']);
        $this->assertSame(1, $theirs['kpis']['profile']['n']);
        $this->assertSame(7, $theirs['kpis']['clicks']['n']);
        $this->assertSame(1, $theirs['kpis']['failed']['n']);
        $this->assertSame([$p->id], array_column($theirs['topPosts']['list'], 'id'));
        // followers are the company's page (accounts are shared by every admin, as on Page growth)
        $this->assertSame(30, $theirs['kpis']['followers']['gained']);
    }

    public function test_an_empty_account_answers_with_zeros(): void
    {
        $d = $this->report(['days' => 30]);

        $this->assertCount(30, $d['buckets']);
        foreach (['published', 'groups', 'profile', 'clicks', 'failed'] as $k) {
            $this->assertSame(0, $d['kpis'][$k]['n'], $k);
            $this->assertSame(array_fill(0, 30, 0), $d['kpis'][$k]['spark'], $k);
        }
        $this->assertNull($d['kpis']['followers']);
        $this->assertNull($d['kpis']['views']);
        $this->assertNull($d['kpis']['engagements']);
        $this->assertSame([], $d['out']);
        $this->assertSame([], $d['byPlace']);
        $this->assertSame([], $d['byCompany']);
        $this->assertSame([], $d['topPosts']['list']);
        $this->assertSame([], $d['topGroups']['list']);
        $this->assertSame([], $d['types']);
        $this->assertSame([], $d['followers']['list']);
        $this->assertSame(array_fill(0, 24, 0), $d['hours']);

        // "All" with nothing yet: the last 7 days
        $all = $this->report(['days' => 0]);
        $this->assertSame('2026-11-19', $all['range']['from']);
        $this->assertCount(7, $all['buckets']);
    }

    public function test_bad_filters_and_guests(): void
    {
        $this->actingAs($this->admin())->getJson(route('studio-flows.report', ['brand' => 99999]))->assertStatus(404)->assertJsonPath('success', false);
        $this->actingAs($this->admin())->getJson(route('studio-flows.report', ['platform' => 'myspace']))->assertStatus(422)->assertJsonPath('success', false);
        $d = $this->report(['days' => 45]);
        $this->assertSame(30, $d['range']['days']);                                   // an unknown range: 30 days

        auth()->logout();
        $this->get(route('studio-flows.report'))->assertRedirect();
    }

    public function test_the_flows_page_has_the_reports_tab(): void
    {
        $u = $this->admin();
        $flow = $this->actingAs($u)->get(route('studio-flows.index'))->assertOk();
        $flow->assertSee('id="flViewReports"', false);
        $flow->assertSee('data-view="reports"', false);
        $flow->assertSee('axis-charts/axis-charts.js', false);
        $flow->assertSee('studio-flows-report.js', false);
        $this->assertMatchesRegularExpression('/id="flViewReports"[^>]*hidden/', $flow->getContent());     // Flow stays the default
        $this->assertDoesNotMatchRegularExpression('/id="flViewFlow"[^>]*hidden/', $flow->getContent());

        $reports = $this->actingAs($u)->get(route('studio-flows.index', ['tab' => 'reports']))->assertOk();
        $this->assertDoesNotMatchRegularExpression('/id="flViewReports"[^>]*hidden/', $reports->getContent());
        $this->assertMatchesRegularExpression('/id="flViewFlow"[^>]*hidden/', $reports->getContent());
        $reports->assertSee('All platforms and shares');
        $reports->assertSee('Facebook groups');
        $reports->assertDontSee('<option value="x">', false);                          // X is turned off in Studio
    }
}
