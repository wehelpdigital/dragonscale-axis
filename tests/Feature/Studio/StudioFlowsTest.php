<?php

namespace Tests\Feature\Studio;

use App\Models\StudioAccount;
use App\Models\StudioBrand;
use App\Models\StudioFbGroup;
use App\Models\StudioGroupShare;
use App\Models\StudioLinkClick;
use App\Models\StudioPost;
use App\Models\StudioPostTarget;
use App\Models\StudioProfileShare;
use App\Models\StudioShortLink;
use App\Models\User;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;

/**
 * 2026-12-04: "animated flows per company: scheduler → Page → my profile →
 * groups → analysis; clicking a node shows its data, how many are still
 * pending in the groups, the analysis." Studio > Flows reads the tables
 * straight (StudioFlowsController), one company at a time, the admin's own
 * rows only.
 */
class StudioFlowsTest extends StudioTestCase
{
    private function at(string $shift)
    {
        return now('Asia/Manila')->modify($shift);
    }

    private function makePost(User $u, StudioBrand $b, array $over = []): StudioPost
    {
        return StudioPost::create(array_merge(['usersId' => $u->id, 'brandId' => $b->id, 'caption' => 'A post ' . Str::random(4), 'status' => 'published',
            'scheduledAt' => $this->at('-2 days'), 'publishedAt' => $this->at('-2 days'), 'delete_status' => 'active'], $over));
    }

    private function fbTarget(StudioPost $p, StudioAccount $acc, array $over = []): StudioPostTarget
    {
        return StudioPostTarget::create(array_merge(['postId' => $p->id, 'accountId' => $acc->id, 'platform' => 'facebook', 'status' => 'published',
            'externalId' => '111_' . $p->id, 'externalUrl' => 'https://www.facebook.com/111_' . $p->id, 'publishedAt' => $p->publishedAt, 'delete_status' => 'active'], $over));
    }

    private function group(User $u, StudioBrand $b, string $name, array $over = []): StudioFbGroup
    {
        $slug = Str::slug($name) . '-' . Str::random(3);

        return StudioFbGroup::create(array_merge(['usersId' => $u->id, 'brandId' => $b->id, 'name' => $name, 'url' => 'https://www.facebook.com/groups/' . $slug . '/',
            'fbGroupId' => $slug, 'status' => 'active', 'membership' => 'member', 'delete_status' => 'active'], $over));
    }

    private function gShare(User $u, StudioFbGroup $g, StudioPost $p, string $status, array $over = []): StudioGroupShare
    {
        return StudioGroupShare::create(array_merge(['usersId' => $u->id, 'brandId' => $g->brandId, 'groupId' => $g->id, 'postId' => $p->id,
            'postUrl' => 'https://www.facebook.com/111_' . $p->id, 'text' => 'Sharing this with the group', 'status' => $status, 'delete_status' => 'active'], $over));
    }

    private function link(User $u, StudioBrand $b, string $channel, array $over = []): StudioShortLink
    {
        return StudioShortLink::create(array_merge(['code' => Str::random(8), 'usersId' => $u->id, 'brandId' => $b->id, 'channel' => $channel,
            'originalUrl' => 'https://anee.io/plan', 'targetUrl' => 'https://anee.io/plan?utm_source=facebook', 'delete_status' => 'active'], $over));
    }

    private function clicks(StudioShortLink $l, int $n, int $unique, int $bots = 0, string $when = '-1 day'): void
    {
        for ($i = 0; $i < $n + $bots; $i++) {
            StudioLinkClick::create(['linkId' => $l->id, 'clickedAt' => $this->at($when), 'ipHash' => hash('sha256', $l->id . '-' . $i),
                'device' => 'mobile', 'isBot' => $i >= $n, 'isUnique' => $i < $unique]);
        }
    }

    private function flow(array $query, ?User $as = null): array
    {
        return $this->actingAs($as ?? $this->admin())->getJson(route('studio-flows.data', $query))->assertOk()->assertJsonPath('success', true)->json('data');
    }

    /** Rows in every table for anee.io: posts, Page posts, a profile share, groups, group shares, links and clicks. */
    private function seedAnee(User $u): array
    {
        $anee = $this->brand('aneeio');
        $acc = $this->account('facebook', ['brandId' => $anee->id, 'name' => 'anee.io Page']);

        $upcoming = $this->makePost($u, $anee, ['status' => 'scheduled', 'scheduledAt' => $this->at('+1 day'), 'publishedAt' => null]);
        $this->fbTarget($upcoming, $acc, ['status' => 'scheduled', 'externalId' => null, 'externalUrl' => null, 'publishedAt' => null]);
        $this->makePost($u, $anee, ['status' => 'draft', 'scheduledAt' => null, 'publishedAt' => null]);
        $p3 = $this->makePost($u, $anee, ['caption' => 'How to plan your rice crop']);
        $t3 = $this->fbTarget($p3, $acc, ['metrics' => ['likes' => 20, 'comments' => 5, 'shares' => 2, 'views' => 400], 'metricsAt' => $this->at('-1 hour')]);
        $p4 = $this->makePost($u, $anee, ['scheduledAt' => $this->at('-5 days'), 'publishedAt' => $this->at('-5 days')]);
        $t4 = $this->fbTarget($p4, $acc, ['metrics' => ['likes' => 10, 'comments' => 1]]);
        $p5 = $this->makePost($u, $anee, ['status' => 'failed', 'publishedAt' => null]);
        $this->fbTarget($p5, $acc, ['status' => 'failed', 'externalId' => null, 'externalUrl' => null, 'publishedAt' => null, 'lastError' => 'The Page token expired.']);

        $ps1 = StudioProfileShare::create(['usersId' => $u->id, 'postId' => $p3->id, 'targetId' => $t3->id, 'brandId' => $anee->id, 'postUrl' => $t3->externalUrl,
            'caption' => 'Proud of this one', 'status' => 'shared', 'sharedAt' => $this->at('-1 day'), 'permalink' => 'https://www.facebook.com/me/posts/9',
            'metrics' => ['reactions' => 4, 'comments' => 1], 'delete_status' => 'active']);
        StudioProfileShare::create(['usersId' => $u->id, 'postId' => $p4->id, 'targetId' => $t4->id, 'brandId' => $anee->id, 'postUrl' => $t4->externalUrl,
            'caption' => 'Look at this', 'status' => 'review', 'dueAt' => $this->at('+1 hour'), 'delete_status' => 'active']);

        $g1 = $this->group($u, $anee, 'Farmers PH', ['needsApproval' => true]);
        $g2 = $this->group($u, $anee, 'Rice Growers');
        $this->group($u, $anee, 'Closed Club', ['membership' => 'not_member']);
        $this->group($u, $anee, 'New One', ['membership' => 'unknown', 'status' => 'paused']);

        $gs1 = $this->gShare($u, $g1, $p3, 'published', ['targetId' => $t3->id, 'sharedAt' => $this->at('-2 days'), 'publishedAt' => $this->at('-2 days'),
            'permalink' => 'https://www.facebook.com/groups/farmers/posts/77', 'nextMetricsAt' => $this->at('+5 days'),
            'metrics' => ['reactions' => 12, 'comments' => 3, 'day' => ['1' => ['reactions' => 5, 'comments' => 1], '3' => ['reactions' => 12, 'comments' => 3]]]]);
        $this->gShare($u, $g2, $p3, 'pending', ['targetId' => $t3->id, 'sharedAt' => $this->at('-1 day')]);
        $gs3 = $this->gShare($u, $g1, $p4, 'published', ['targetId' => $t4->id, 'sharedAt' => $this->at('-5 days'), 'publishedAt' => $this->at('-5 days'),
            'metrics' => ['reactions' => 2, 'comments' => 0, 'day' => ['1' => ['reactions' => 1, 'comments' => 0], '3' => ['reactions' => 2, 'comments' => 0]]]]);
        $this->gShare($u, $g2, $p4, 'declined', ['targetId' => $t4->id, 'sharedAt' => $this->at('-4 days')]);
        $this->gShare($u, $g1, $p3, 'review', ['targetId' => $t3->id, 'dueAt' => $this->at('+2 hours')]);
        $this->gShare($u, $g2, $p4, 'ready', ['targetId' => $t4->id, 'dueAt' => $this->at('+3 hours')]);

        $this->clicks($this->link($u, $anee, 'facebook', ['postId' => $p3->id, 'targetId' => $t3->id]), 3, 2, 1);
        $this->clicks($this->link($u, $anee, 'group', ['postId' => $p3->id, 'groupShareId' => $gs1->id]), 4, 3);
        $this->clicks($this->link($u, $anee, 'profile', ['postId' => $p3->id, 'profileShareId' => $ps1->id]), 1, 1);
        $this->link($u, $anee, 'group', ['postId' => $p4->id, 'groupShareId' => $gs3->id]);

        return compact('anee', 'upcoming', 'p3', 'p4', 'g1', 'g2', 'gs1', 'gs3');
    }

    public function test_the_page_shows_a_tab_per_company_and_the_scheduler_links_to_it(): void
    {
        $this->getJson(route('studio-flows.data'))->assertStatus(401);
        $this->get(route('studio-flows.index'))->assertRedirect();

        $page = $this->actingAs($this->admin())->get(route('studio-flows.index', ['brand' => $this->brand('johntugare')->id]))->assertOk()
            ->assertSee('STUDIO_FLOWS', false)->assertSee('flCols', false)->assertSee('studio-app/js/studio-flows.js', false)
            ->assertSee('studio-app/css/studio-flows.css', false)->assertSee('apexcharts.min.js', false)
            ->assertSee('anee.io')->assertSee('John Tugare')->assertSee('Dragon Scale Games');
        // the asked-for company's tab is the open one, in its own colours
        $this->assertMatchesRegularExpression('/class="fl-tab is-on"[^>]*data-brand="' . $this->brand('johntugare')->id . '"/', $page->getContent());
        $this->assertStringContainsString('--fl-c: #', $page->getContent());

        $this->actingAs($this->admin())->get(route('studio-scheduler.index'))->assertOk()->assertSee(route('studio-flows.index'), false)->assertSee('Flows');
    }

    public function test_each_box_counts_its_own_rows_for_the_company(): void
    {
        $u = $this->admin();
        $s = $this->seedAnee($u);
        // John Tugare's rows stay on John Tugare's flow
        $jt = $this->brand('johntugare');
        $jtGroup = $this->group($u, $jt, 'Founders Circle');
        $this->gShare($u, $jtGroup, $this->makePost($u, $jt), 'published', ['publishedAt' => $this->at('-1 day'), 'sharedAt' => $this->at('-1 day')]);

        $d = $this->flow(['brand' => $s['anee']->id, 'days' => 7]);

        $this->assertSame([7, $s['anee']->id, 'anee.io'], [$d['days'], $d['brand']['id'], $d['brand']['name']]);
        $this->assertMatchesRegularExpression('/^#[0-9a-f]{6}$/', $d['brand']['deep']);

        // Scheduled
        $this->assertSame([1, 1, 0, 1, 1], [$d['scheduled']['n'], $d['scheduled']['scheduled'], $d['scheduled']['going'], $d['scheduled']['drafts'], $d['scheduled']['failed']]);
        $this->assertSame($s['upcoming']->scheduledAt->format('M j, g:i A'), $d['scheduled']['next']);

        // Facebook Page
        $pg = $d['page'];
        $this->assertSame([true, 'anee.io Page', 2, 1, 1, 30, 6, 2, 400], [$pg['connected'], $pg['account'], $pg['live'], $pg['waiting'], $pg['failed'], $pg['reactions'], $pg['comments'], $pg['shares'], $pg['views']]);
        $row = collect($pg['items'])->firstWhere('postId', $s['p3']->id);
        $this->assertSame(['shared', 3, 1, 1, 8], [$row['profile']['status'], $row['groups']['total'], $row['groups']['published'], $row['groups']['pending'], $row['clicks']]);
        $this->assertSame('https://www.facebook.com/111_' . $s['p3']->id, $row['url']);
        $bad = collect($pg['items'])->firstWhere('status', 'failed');
        $this->assertSame('The Page token expired.', $bad['error']);
        // 2026-12-18: its Retry is beside the error (no "It went out" on the Page); the others have none
        $this->assertSame(['postId' => $bad['postId'], 'targetId' => $bad['id'], 'ext' => false], $bad['failed']);
        $this->assertSame([null], collect($pg['items'])->where('status', '!=', 'failed')->pluck('failed')->unique()->values()->all());

        // My profile
        $this->assertSame([1, 1, 2], [$d['profile']['shared'], $d['profile']['review'], $d['profile']['total']]);
        $this->assertSame('review', $d['profile']['items'][0]['status']); // what needs the admin first
        $this->assertSame(['https://www.facebook.com/me/posts/9', 4, 1], [$d['profile']['items'][1]['permalink'], $d['profile']['items'][1]['metrics']['reactions'], $d['profile']['items'][1]['clicks']]);

        // Groups: 2 planned (1 waiting for the OK) · 1 waiting for the admins · 2 in groups · 1 declined; 4 groups, 2 joined
        $g = $d['groups'];
        $this->assertSame([2, 1, 1, 2, 1, 6], [$g['planned'], $g['review'], $g['pending'], $g['published'], $g['declined'], $g['total']]);
        $this->assertSame(['total' => 4, 'joined' => 2, 'notJoined' => 1, 'requested' => 0, 'unknown' => 1, 'paused' => 1, 'needsApproval' => 1], $g['groups']);
        $this->assertSame('review', $g['items'][0]['status']);
        $this->assertSame(['Waiting for the group admins', 'bg-warning text-dark'], [$g['items'][1]['statusLabel'], $g['items'][1]['statusClass']]);
        $published = collect($g['items'])->firstWhere('id', $s['gs1']->id);
        $this->assertSame(['Farmers PH', 'https://www.facebook.com/groups/farmers/posts/77', 12, 4], [$published['group'], $published['permalink'], $published['metrics']['reactions'], $published['clicks']]);
        $farmers = collect($g['list'])->firstWhere('id', $s['g1']->id);
        $this->assertEquals(['member', 'Joined', true, 3, 2, 7.0, 1.5, 4], [$farmers['membership'], $farmers['membershipLabel'], $farmers['needsApproval'], $farmers['shares'], $farmers['published'], $farmers['avgReactions'], $farmers['avgComments'], $farmers['clicks']]);
        $this->assertNull(collect($g['items'])->firstWhere('group', 'Founders Circle'));

        // Clicks (bots apart)
        $c = $d['clicks'];
        $this->assertSame([8, 6, 1, 4], [$c['n'], $c['unique'], $c['bots'], $c['links']]);
        $this->assertSame(['group', 4], [$c['byChannel'][0]['key'], $c['byChannel'][0]['clicks']]);
        $this->assertSame(8, array_sum(array_column($c['byDay'], 'clicks')));
        $this->assertCount(8, $c['byDay']); // 7 days back to today
        $this->assertSame(['Farmers PH', 4], [$c['top'][0]['where'], $c['top'][0]['clicks']]);

        // Analysis
        $a = $d['analysis'];
        $this->assertEquals(['shares' => 2, 'reactions' => 14, 'comments' => 3, 'avgReactions' => 7.0, 'avgComments' => 1.5], $a['day3']);
        $this->assertEquals([2.0, 2, 1, 58], [$a['clicksPerShare'], $a['measured'], $a['waitingNumbers'], $a['n']]);
        $this->assertEquals(['Farmers PH', 10.5], [$a['bestGroups'][0]['name'], $a['bestGroups'][0]['score']]);
        $this->assertCount(1, $a['bestGroups']); // a group with nothing in it yet is not ranked
        $this->assertSame([$s['gs3']->id, $s['gs1']->id], array_column($a['perShare'], 'id')); // oldest first
        $this->assertSame([['reactions' => 5, 'comments' => 1], ['reactions' => 12, 'comments' => 3], null], [$a['perShare'][1]['d1'], $a['perShare'][1]['d3'], $a['perShare'][1]['d7']]);
        $this->assertSame([$s['p3']->id, 27, 1, 15, 5, 8, 55], [$a['bestPosts'][0]['postId'], $a['bestPosts'][0]['page'], $a['bestPosts'][0]['groups'], $a['bestPosts'][0]['groupEng'], $a['bestPosts'][0]['profileEng'], $a['bestPosts'][0]['clicks'], $a['bestPosts'][0]['total']]);

        // the tabs: what waits for the admin's OK, per company
        $tab = collect($d['tabs'])->firstWhere('id', $s['anee']->id);
        $this->assertSame([2, 1], [$tab['review'], $tab['scheduled']]);

        // John Tugare's flow has only its own group share
        $j = $this->flow(['brand' => $jt->id, 'days' => 7]);
        $this->assertSame([1, 1, 0, 0], [$j['groups']['published'], $j['groups']['groups']['total'], $j['clicks']['n'], $j['page']['live']]);
    }

    public function test_another_admins_posts_shares_groups_and_clicks_are_not_counted(): void
    {
        $me = $this->admin();
        $s = $this->seedAnee($me);
        $other = $this->admin('other@example.test');
        $op = $this->makePost($other, $s['anee'], ['status' => 'scheduled', 'scheduledAt' => $this->at('+2 days'), 'publishedAt' => null]);
        $og = $this->group($other, $s['anee'], 'Their Group');
        $ogs = $this->gShare($other, $og, $op, 'published', ['publishedAt' => $this->at('-1 day'), 'sharedAt' => $this->at('-1 day'), 'metrics' => ['reactions' => 99, 'comments' => 9]]);
        $this->gShare($other, $og, $op, 'review');
        $ot = $this->fbTarget($op, StudioAccount::where('platform', 'facebook')->firstOrFail(), ['status' => 'scheduled', 'externalId' => null, 'publishedAt' => null]);
        StudioProfileShare::create(['usersId' => $other->id, 'postId' => $op->id, 'targetId' => $ot->id, 'brandId' => $s['anee']->id, 'postUrl' => 'https://www.facebook.com/x', 'status' => 'review', 'delete_status' => 'active']);
        $this->clicks($this->link($other, $s['anee'], 'group', ['groupShareId' => $ogs->id]), 50, 40);

        $d = $this->flow(['brand' => $s['anee']->id, 'days' => 7]);
        $this->assertSame([1, 2, 4, 1, 8, 58], [$d['scheduled']['n'], $d['groups']['published'], $d['groups']['groups']['total'], $d['profile']['review'], $d['clicks']['n'], $d['analysis']['n']]);
        $this->assertSame(2, collect($d['tabs'])->firstWhere('id', $s['anee']->id)['review']);

        // and they see only theirs
        $t = $this->flow(['brand' => $s['anee']->id, 'days' => 7], $other);
        $this->assertSame([1, 1, 1, 1, 50, 0], [$t['scheduled']['n'], $t['groups']['published'], $t['groups']['groups']['total'], $t['groups']['review'], $t['clicks']['n'], $t['page']['live']]);
        $this->assertSame(2, collect($t['tabs'])->firstWhere('id', $s['anee']->id)['review']);
    }

    public function test_the_days_filter_keeps_old_results_out_but_shows_what_is_still_on_its_way(): void
    {
        $u = $this->admin();
        $anee = $this->brand('aneeio');
        $acc = $this->account('facebook');
        $old = $this->makePost($u, $anee, ['scheduledAt' => $this->at('-40 days'), 'publishedAt' => $this->at('-40 days')]);
        $this->fbTarget($old, $acc, ['metrics' => ['likes' => 7, 'comments' => 2]]);
        $g = $this->group($u, $anee, 'Old Friends');
        $gs = $this->gShare($u, $g, $old, 'published', ['sharedAt' => $this->at('-40 days'), 'publishedAt' => $this->at('-40 days'), 'metrics' => ['reactions' => 3, 'comments' => 1]]);
        $this->gShare($u, $g, $old, 'pending', ['sharedAt' => $this->at('-39 days')]); // never approved: still waiting
        $this->clicks($this->link($u, $anee, 'group', ['postId' => $old->id, 'groupShareId' => $gs->id]), 2, 2, 0, '-40 days');

        $d30 = $this->flow(['brand' => $anee->id, 'days' => 30]);
        $this->assertSame([0, 0, 1, 0, 0, 0], [$d30['page']['live'], $d30['groups']['published'], $d30['groups']['pending'], $d30['clicks']['n'], $d30['analysis']['n'], count($d30['analysis']['bestGroups'])]);
        $this->assertCount(31, $d30['clicks']['byDay']);

        $d90 = $this->flow(['brand' => $anee->id, 'days' => 90]);
        $this->assertSame([1, 1, 1, 2, 13, 'Old Friends'], [$d90['page']['live'], $d90['groups']['published'], $d90['groups']['pending'], $d90['clicks']['n'], $d90['analysis']['n'], $d90['analysis']['bestGroups'][0]['name']]);

        // anything else falls back to 30 days
        $this->assertSame(30, $this->flow(['brand' => $anee->id, 'days' => 5])['days']);
    }

    public function test_empty_states_have_zeros_and_their_next_steps(): void
    {
        $jt = $this->brand('johntugare');
        $d = $this->flow(['brand' => $jt->id]);

        $this->assertSame(30, $d['days']);
        $this->assertSame([0, 0, false, 0, 0, 0, 0, 0], [$d['scheduled']['n'], $d['page']['live'], $d['page']['connected'], $d['groups']['groups']['total'], $d['groups']['total'], $d['clicks']['links'], $d['clicks']['n'], $d['analysis']['n']]);
        $this->assertSame([[], [], [], [], [], []], [$d['scheduled']['items'], $d['page']['items'], $d['profile']['items'], $d['groups']['items'], $d['clicks']['top'], $d['analysis']['bestPosts']]);
        $this->assertSame(['installed' => true, 'paired' => false, 'on' => false, 'online' => false, 'brand' => true], $d['profile']['setup']);
        $this->assertNull($d['analysis']['clicksPerShare']);
        $this->assertSame(['profile' => true, 'groups' => true, 'links' => true], $d['parts']);
        // "No groups for John Tugare yet — add them" goes to the Groups page (once that page is on the server)
        $this->assertSame(Route::has('studio-groups.index') ? route('studio-groups.index', ['brand' => $jt->id]) : null, $d['links']['groups']);
        $this->assertSame(route('studio-settings.index') . '#share', $d['links']['share']);
        $js = file_get_contents(public_path('studio-app/js/studio-flows.js'));
        $this->assertStringContainsString("'No groups for ' + name + ' yet'", $js);
        $this->assertStringContainsString('Add groups for', $js);

        // no company given: the first one; an unknown one: a plain answer
        $this->assertSame($this->brand('aneeio')->id, $this->flow([])['brand']['id']);
        $this->actingAs($this->admin())->getJson(route('studio-flows.data', ['brand' => 999999]))->assertStatus(404)->assertJsonPath('success', false);
        $this->actingAs($this->admin())->get(route('studio-flows.index'))->assertOk();

        // no companies at all
        StudioBrand::query()->update(['delete_status' => 'deleted']);
        $this->actingAs($this->admin())->get(route('studio-flows.index'))->assertOk()->assertSee('No companies yet.');
        $this->assertNull($this->flow([])['brand']);
    }

    /**
     * 2026-12-09, the user: "update the flows to include all platforms to show like IG, Reddit, etc.
     * if not selected to publish or activated, no need to include it." A box per platform the
     * company posts to that has an account or posts; the Page chain only once Facebook is set up.
     */
    public function test_every_platform_the_company_uses_gets_a_box_and_the_rest_stay_out(): void
    {
        $u = $this->admin();
        $anee = $this->brand('aneeio');
        $anee->update(['platforms' => ['facebook', 'instagram', 'youtube', 'tiktok', 'reddit']]);
        $ig = $this->account('instagram', ['brandId' => $anee->id, 'name' => 'anee.io IG']);
        $this->account('youtube', ['brandId' => $anee->id, 'name' => 'anee.io YouTube', 'status' => 'expired']);

        $live = $this->makePost($u, $anee, ['caption' => 'Rice tips on Instagram']);
        StudioPostTarget::create(['postId' => $live->id, 'accountId' => $ig->id, 'platform' => 'instagram', 'status' => 'published', 'externalId' => 'ig1',
            'externalUrl' => 'https://www.instagram.com/p/abc/', 'publishedAt' => $live->publishedAt, 'metrics' => ['likes' => 9, 'comments' => 2, 'views' => 120], 'delete_status' => 'active']);
        $soon = $this->makePost($u, $anee, ['status' => 'scheduled', 'scheduledAt' => $this->at('+1 day'), 'publishedAt' => null]);
        StudioPostTarget::create(['postId' => $soon->id, 'accountId' => $ig->id, 'platform' => 'instagram', 'status' => 'scheduled', 'delete_status' => 'active']);
        // a draft and a post on a platform the company no longer posts to are left out
        $draft = $this->makePost($u, $anee, ['status' => 'draft', 'scheduledAt' => null, 'publishedAt' => null]);
        StudioPostTarget::create(['postId' => $draft->id, 'accountId' => $ig->id, 'platform' => 'instagram', 'status' => 'draft', 'delete_status' => 'active']);
        $li = StudioAccount::create(['usersId' => $u->id, 'brandId' => $anee->id, 'platform' => 'linkedin', 'externalId' => 'li-1', 'name' => 'Old LinkedIn',
            'status' => 'connected', 'delete_status' => 'active']);
        StudioPostTarget::create(['postId' => $this->makePost($u, $anee)->id, 'accountId' => $li->id, 'platform' => 'linkedin', 'status' => 'published',
            'publishedAt' => $this->at('-1 day'), 'metrics' => ['likes' => 50], 'delete_status' => 'active']);
        $this->clicks($this->link($u, $anee, 'instagram', ['postId' => $live->id]), 2, 2);

        $d = $this->flow(['brand' => $anee->id]);

        // Instagram (an account and posts) and YouTube (an account) get boxes; TikTok and Reddit have neither, LinkedIn is not ticked
        $this->assertSame(['instagram', 'youtube'], array_column($d['platforms'], 'key'));
        [$p, $yt] = $d['platforms'];
        $this->assertSame(['Instagram', true, true, ['anee.io IG'], 1, 1, 0, 0, 9, 2, 120, 2], [$p['label'], $p['connected'], $p['accountOk'], $p['accounts'], $p['live'], $p['waiting'], $p['going'], $p['failed'], $p['reactions'], $p['comments'], $p['views'], $p['clicks']]);
        $this->assertSame(1, $p['n']);
        $this->assertSame([$soon->id, $live->id], array_column($p['items'], 'postId')); // what is on its way first
        $this->assertSame(['https://www.instagram.com/p/abc/', 9], [$p['items'][1]['url'], $p['items'][1]['metrics']['reactions']]);
        $this->assertSame([true, false, 0, []], [$yt['connected'], $yt['accountOk'], $yt['live'], $yt['items']]);
        $this->assertFalse($p['viaExtension']);

        // no Page, profile shares or groups yet: no Facebook chain, and the analysis counts Instagram
        $this->assertFalse($d['fbChain']);
        $this->assertSame([11, 11], [$d['analysis']['otherEng'], $d['analysis']['n']]);
        $best = collect($d['analysis']['bestPosts'])->firstWhere('postId', $live->id);
        $this->assertSame([11, ['Instagram'], 13], [$best['other'], $best['otherOn'], $best['total']]);

        // once the Page is connected, the chain is back
        $this->account('facebook', ['brandId' => $anee->id, 'name' => 'anee.io Page']);
        $this->assertTrue($this->flow(['brand' => $anee->id])['fbChain']);

        // John Tugare posts to his own profile: a box for it once it has posts, and no Page chain
        $jt = $this->brand('johntugare');
        $prof = StudioAccount::create(['usersId' => $u->id, 'brandId' => $jt->id, 'platform' => 'fbprofile', 'externalId' => 'me', 'name' => 'John Tugare',
            'status' => 'connected', 'delete_status' => 'active']);
        StudioPostTarget::create(['postId' => $this->makePost($u, $jt)->id, 'accountId' => $prof->id, 'platform' => 'fbprofile', 'status' => 'published',
            'publishedAt' => $this->at('-1 day'), 'delete_status' => 'active']);
        $j = $this->flow(['brand' => $jt->id]);
        $this->assertFalse($j['fbChain']);
        $this->assertSame(['fbprofile'], array_column($j['platforms'], 'key'));
        $this->assertSame([true, 1], [$j['platforms'][0]['viaExtension'], $j['platforms'][0]['live']]);

        $js = file_get_contents(public_path('studio-app/js/studio-flows.js'));
        $this->assertStringContainsString("'pl-' + ", $js);
        $this->assertStringContainsString('function vPlatform', $js);
    }

    /** 2026-12-08: Flows is the one place to see and OK the shares (the Scheduler's own flow was removed). */
    public function test_a_post_that_failed_on_my_own_profile_is_retried_from_flows(): void
    {
        $u = $this->admin();
        $jt = $this->brand('johntugare');
        $acc = \App\Services\Studio\StudioExtensionPosts::addAccount($jt, 'fbprofile', [], $u->id);
        $p = $this->makePost($u, $jt, ['caption' => 'Freelancers! I built a flow that comments on LinkedIn for me.', 'status' => 'failed', 'scheduledAt' => $this->at('-1 hour'), 'publishedAt' => null]);
        $t = $this->fbTarget($p, $acc, ['platform' => 'fbprofile', 'status' => 'failed', 'externalId' => null, 'externalUrl' => null, 'publishedAt' => null,
            'processing' => ['via' => 'extension', 'step' => 'failed', 'lastCode' => 'unsure'], 'lastError' => 'Post was pressed and Facebook was still posting after 40 seconds (its box did not close).']);
        $row = fn () => collect(collect($this->flow(['brand' => $jt->id])['platforms'])->firstWhere('key', 'fbprofile')['items'])->firstWhere('id', $t->id);

        $this->assertSame(['postId' => $p->id, 'targetId' => $t->id, 'ext' => true], $row()['failed']);
        $this->actingAs($u)->get(route('studio-flows.index', ['brand' => $jt->id]))->assertOk()
            ->assertViewHas('routes', fn ($r) => $r['postAction'] === route('studio-scheduler.action'));
        $this->actingAs($u)->postJson(route('studio-scheduler.action'), ['id' => $p->id, 'action' => 'retry', 'targetId' => $t->id])->assertOk();
        \App\Services\Studio\StudioPublisher::publishDue();
        $this->assertSame(['processing', null, null, null], [$row()['status'], $row()['error'], $row()['failed'], $row()['note']]);

        // what it waits for is said here too
        $t->refresh()->update(['processing' => array_merge($t->processing, ['note' => 'Waiting: the extension in your Chrome is version 1.9.0.'])]);
        $this->assertSame('Waiting: the extension in your Chrome is version 1.9.0.', $row()['note']);

        // and the Scheduler opens on the failed ones when asked
        $this->actingAs($u)->get(route('studio-scheduler.index', ['show' => 'failed']))->assertOk()->assertViewHas('preFailed', true);
        $this->actingAs($u)->get(route('studio-scheduler.index'))->assertOk()->assertViewHas('preFailed', false);
    }

    /**
     * 2026-12-24, the user: "if there are issues in posting in scheduler the only option is retry and it went out.
     * let's have another option to cancel for that particular platform on the scheduled post".
     */
    public function test_one_platform_of_a_post_is_canceled_and_the_other_platforms_go_on(): void
    {
        $u = $this->admin();
        $anee = $this->brand();
        $fb = $this->account('facebook', ['name' => 'anee.io Page']);
        $ig = $this->account('instagram', ['name' => 'anee.io IG', 'externalId' => 'ig-1']);
        $act = fn (array $body) => $this->actingAs($u)->postJson(route('studio-scheduler.action'), $body);

        // published on the Page, failed on Instagram: cancelling Instagram leaves a published post, nothing to retry
        $p = $this->makePost($u, $anee, ['status' => 'partial']);
        $this->fbTarget($p, $fb);
        $bad = $this->fbTarget($p, $ig, ['platform' => 'instagram', 'status' => 'failed', 'externalId' => null, 'externalUrl' => null, 'publishedAt' => null, 'lastError' => 'The video is too long for Instagram.']);
        $this->assertNotNull($bad->failedActs());
        $act(['id' => $p->id, 'action' => 'cancelTarget', 'targetId' => $bad->id])->assertOk()
            ->assertJsonPath('message', 'Canceled on Instagram: it will not be posted there. The other platforms of the post are not changed.');
        $this->assertSame(['canceled', 'published'], [$bad->fresh()->status, $p->fresh()->status]);
        $this->assertNull($bad->fresh()->failedActs());
        $this->assertSame('The video is too long for Instagram.', $bad->fresh()->lastError, 'why it failed is kept');
        $act(['id' => $p->id, 'action' => 'retry', 'targetId' => $bad->id])->assertStatus(422);
        $act(['id' => $p->id, 'action' => 'cancelTarget', 'targetId' => $bad->id])->assertStatus(422)
            ->assertJsonPath('message', 'It is canceled on Instagram already: there is nothing to cancel.');

        // a scheduled post: one platform taken off, the other still goes; the last one off cancels the post
        $s = $this->makePost($u, $anee, ['status' => 'scheduled', 'scheduledAt' => $this->at('+1 day'), 'publishedAt' => null]);
        $sf = $this->fbTarget($s, $fb, ['status' => 'scheduled', 'externalId' => null, 'externalUrl' => null, 'publishedAt' => null]);
        $si = $this->fbTarget($s, $ig, ['platform' => 'instagram', 'status' => 'scheduled', 'externalId' => null, 'externalUrl' => null, 'publishedAt' => null]);
        $act(['id' => $s->id, 'action' => 'cancelTarget', 'targetId' => $si->id])->assertOk();
        $this->assertSame(['scheduled', 'canceled', 'scheduled'], [$sf->fresh()->status, $si->fresh()->status, $s->fresh()->status]);
        $act(['id' => $s->id, 'action' => 'cancelTarget', 'targetId' => $sf->id])->assertOk();
        $this->assertSame('canceled', $s->fresh()->status);

        // failed everywhere: one cancelled, the post still waits for the other; going out right now cannot be cancelled
        $f = $this->makePost($u, $anee, ['status' => 'failed', 'publishedAt' => null]);
        $ff = $this->fbTarget($f, $fb, ['status' => 'failed', 'externalId' => null, 'externalUrl' => null, 'publishedAt' => null]);
        $fi = $this->fbTarget($f, $ig, ['platform' => 'instagram', 'status' => 'publishing', 'externalId' => null, 'externalUrl' => null, 'publishedAt' => null]);
        $act(['id' => $f->id, 'action' => 'cancelTarget', 'targetId' => $fi->id])->assertStatus(422)->assertJsonPath('message', 'It is going out on Instagram right now. Wait a minute.');
        $fi->update(['status' => 'failed']);
        $act(['id' => $f->id, 'action' => 'cancelTarget', 'targetId' => $ff->id])->assertOk();
        $this->assertSame('failed', $f->fresh()->status);
        $act(['id' => $f->id, 'action' => 'cancelTarget', 'targetId' => $fi->id])->assertOk();
        $this->assertSame('canceled', $f->fresh()->status);

        // a Facebook profile post waiting for the Sharer extension is taken back; someone else's post is not found
        $jt = $this->brand('johntugare');
        $prof = \App\Services\Studio\StudioExtensionPosts::addAccount($jt, 'fbprofile', [], $u->id);
        $e = $this->makePost($u, $jt, ['status' => 'publishing', 'publishedAt' => null]);
        $et = $this->fbTarget($e, $prof, ['platform' => 'fbprofile', 'status' => 'processing', 'externalId' => null, 'externalUrl' => null, 'publishedAt' => null,
            'processing' => ['via' => 'extension', 'step' => 'waiting']]);
        $act(['id' => $e->id, 'action' => 'cancelTarget', 'targetId' => $et->id])->assertOk();
        $this->assertSame(['canceled', 'canceled'], [$et->fresh()->status, $e->fresh()->status]);
        $this->actingAs($this->admin('other@example.test'))->postJson(route('studio-scheduler.action'), ['id' => $p->id, 'action' => 'cancelTarget', 'targetId' => $bad->id])->assertStatus(404);

        // the buttons: in the Scheduler's post view and beside a failed post in Flows / Logs
        $this->assertStringContainsString("action: 'cancelTarget'", file_get_contents(public_path('studio-app/js/studio-scheduler.js')));
        $this->assertStringContainsString("b('cancelTarget', 'Cancel'", file_get_contents(public_path('studio-app/js/studio-core.js')));
    }

    public function test_shares_waiting_for_the_ok_are_approved_in_flows_and_the_page_opens_on_their_company(): void
    {
        $u = $this->admin();
        $this->brand('johntugare');
        $seed = $this->seedAnee($u);
        $this->actingAs($u)->get(route('studio-flows.index'))->assertOk()->assertSee('studio-share-action', false)->assertSee('studio-groups-share', false);

        $d = $this->flow(['brand' => $seed['anee']->id]);
        $profile = collect($d['profile']['items'])->firstWhere('status', 'review');
        $this->assertSame([true, 'Look at this'], [$profile['editable'], $profile['full']]);
        $this->assertFalse(collect($d['profile']['items'])->firstWhere('status', 'shared')['editable']);
        $group = collect($d['groups']['items'])->firstWhere('status', 'review');
        $this->assertSame([true, 'Sharing this with the group'], [$group['editable'], $group['full']]);
        $this->assertNull(collect($d['groups']['items'])->firstWhere('status', 'published')['full']);

        // the buttons post to the same endpoints the Groups page and the old Scheduler flow used
        $this->actingAs($u)->postJson(route('studio-groups.share'), ['id' => $group['id'], 'action' => 'approve', 'text' => 'Para sa mga ka-farmer.'])->assertOk();
        $this->assertSame('ready', StudioGroupShare::find($group['id'])->status);
        $this->actingAs($u)->postJson(route('studio-share.action'), ['id' => $profile['id'], 'action' => 'approve', 'caption' => 'Proud of this.'])->assertOk();
        $this->assertSame(['ready', 'Proud of this.'], [StudioProfileShare::find($profile['id'])->status, StudioProfileShare::find($profile['id'])->caption]);

        // anee.io has nothing waiting now; a share of John Tugare's waits: his tab opens (not the first company's)
        $jt = $this->brand('johntugare');
        $jtPost = $this->makePost($u, $jt);
        $jtTarget = $this->fbTarget($jtPost, $this->account('facebook', ['brandId' => $jt->id, 'name' => 'John Tugare Page', 'externalId' => 'jt-page']));
        StudioProfileShare::create(['usersId' => $u->id, 'postId' => $jtPost->id, 'targetId' => $jtTarget->id, 'brandId' => $jt->id, 'postUrl' => $jtTarget->externalUrl,
            'caption' => 'Worth a read', 'status' => 'review', 'dueAt' => $this->at('+1 hour'), 'delete_status' => 'active']);
        $html = $this->actingAs($u)->get(route('studio-flows.index'))->getContent();
        $this->assertMatchesRegularExpression('/class="fl-tab is-on"[^>]*data-brand="' . $jt->id . '"/', $html);
        $this->assertMatchesRegularExpression('/class="fl-tab is-on"[^>]*data-brand="' . $seed['anee']->id . '"/', $this->actingAs($u)->get(route('studio-flows.index', ['brand' => $seed['anee']->id]))->getContent(), 'an asked-for company still wins');
    }

    /** 2026-12-08: "in clicks, the items should be clickable". Each link carries what it shows when opened. */
    public function test_each_clicked_link_says_where_it_was_posted_where_its_clicks_came_from_and_by_day(): void
    {
        $u = $this->admin();
        $seed = $this->seedAnee($u);
        $top = collect($this->flow(['brand' => $seed['anee']->id, 'days' => 7])['clicks']['top'])->keyBy('channel');

        $group = $top['group'];
        $this->assertSame(['https://www.facebook.com/groups/farmers/posts/77', 'Open the group post', 4], [$group['placeUrl'], $group['placeLabel'], $group['clicks']]);
        $this->assertStringContainsString('/go?c=', $group['shortUrl']);
        $this->assertCount(8, $group['days'], '7 days back and today');
        $this->assertSame(4, array_sum(array_column($group['days'], 'n')));
        $this->assertSame([['label' => 'mobile', 'n' => 4]], $group['devices']);
        $this->assertSame('no referrer (apps, copied link)', $group['from'][0]['label']);

        $this->assertSame(['https://www.facebook.com/111_' . $seed['p3']->id, 'Open the Facebook Page post', 3], [$top['facebook']['placeUrl'], $top['facebook']['placeLabel'], $top['facebook']['clicks']], 'bots not counted');
        $this->assertSame(['https://www.facebook.com/me/posts/9', 'Open my profile post'], [$top['profile']['placeUrl'], $top['profile']['placeLabel']]);
    }
}
