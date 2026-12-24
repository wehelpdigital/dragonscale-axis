<?php

namespace Tests\Feature\Studio;

use App\Models\StudioAccount;
use App\Models\StudioBrand;
use App\Models\StudioFbGroup;
use App\Models\StudioGroupCampaign;
use App\Models\StudioGroupShare;
use App\Models\StudioPost;
use App\Models\StudioPostTarget;
use App\Models\StudioProfileShare;
use App\Models\StudioShareSetting;
use App\Models\User;
use App\Services\Studio\StudioColors;
use App\Services\Studio\StudioGroupCampaigns;
use Carbon\Carbon;
use Illuminate\Support\Str;

/**
 * 2026-12-15: "in the scheduler, grey out already posted or done days with all
 * of the days done in it so that you know what is still in process. also change
 * colors based on the platform and the company". The Scheduler's calendar feed
 * (studio-scheduler.data) answers {events, days}: an event per place a post goes
 * (an account at its own time, the group shares of a post per day, its profile
 * share) with its place, company and state, and each day's state (done /
 * attention / open) for the company asked for. The colours are StudioColors.
 *
 * Time is frozen at 2026-11-25 10:00 Manila (StudioTestCase::NOW).
 */
class StudioSchedulerCalendarTest extends StudioTestCase
{
    private function at(string $date, string $time = '10:00:00'): Carbon
    {
        return Carbon::parse($date . ' ' . $time, 'Asia/Manila');
    }

    private function makePost(User $u, StudioBrand $b, string $status, string $date, array $over = []): StudioPost
    {
        return StudioPost::create(array_merge(['usersId' => $u->id, 'brandId' => $b->id, 'caption' => 'A post ' . Str::random(4), 'status' => $status,
            'scheduledAt' => $this->at($date), 'delete_status' => 'active'], $over));
    }

    private function target(StudioPost $p, StudioAccount $acc, string $status, array $over = []): StudioPostTarget
    {
        return StudioPostTarget::create(array_merge(['postId' => $p->id, 'accountId' => $acc->id, 'platform' => $acc->platform, 'status' => $status,
            'scheduledAt' => $p->scheduledAt, 'publishedAt' => $status === 'published' ? $p->scheduledAt : null, 'delete_status' => 'active'], $over));
    }

    private function feed(array $query = [], ?User $as = null): array
    {
        return $this->actingAs($as ?? $this->admin())
            ->getJson(route('studio-scheduler.data', $query + ['start' => '2026-11-16T00:00:00+08:00', 'end' => '2026-11-30T00:00:00+08:00']))
            ->assertOk()->assertJsonPath('success', true)->json('data');
    }

    /**
     * Two weeks of anee.io and John Tugare posts in every state:
     *   Nov 18  all done (Facebook + Instagram posted, shared to the profile, two groups: in / declined)
     *   Nov 19  done on purpose (a canceled post, a skipped profile share)
     *   Nov 20  mixed: Facebook posted, Instagram failed
     *   Nov 21  Facebook posted, a group share waiting for the group admins
     *   Nov 22  Facebook posted, the profile share waiting for the admin's OK
     *   Nov 23  anee.io posted, John Tugare failed
     *   Nov 24  posted (and another admin's failed post)
     *   Nov 25  today: posting now
     *   Nov 26  scheduled; its Instagram at its own AI-picked time on Nov 28
     *   Nov 27  a draft with a time
     * plus a deleted post and a deleted target (failed) on Nov 18, and a post before the range.
     */
    private function seedWeeks(): array
    {
        $u = $this->admin();
        $anee = $this->brand('aneeio');
        $jt = $this->brand('johntugare');
        $fb = $this->account('facebook', ['brandId' => $anee->id, 'name' => 'anee.io Page', 'externalId' => 'fb-anee']);
        $ig = $this->account('instagram', ['brandId' => $anee->id, 'name' => 'anee.io IG', 'externalId' => 'ig-anee']);
        $jtFb = $this->account('facebook', ['brandId' => $jt->id, 'name' => 'JT Page', 'externalId' => 'fb-jt']);
        $group = fn (string $name) => StudioFbGroup::create(['usersId' => $u->id, 'brandId' => $anee->id, 'name' => $name, 'url' => 'https://www.facebook.com/groups/' . Str::slug($name) . '/',
            'fbGroupId' => Str::slug($name), 'status' => 'active', 'membership' => 'member', 'delete_status' => 'active']);
        $g1 = $group('Farmers PH');
        $g2 = $group('Rice Growers');
        $share = fn (StudioPost $p, StudioPostTarget $t, StudioFbGroup $g, string $status, Carbon $when) => StudioGroupShare::create(['usersId' => $u->id, 'brandId' => $anee->id,
            'groupId' => $g->id, 'postId' => $p->id, 'targetId' => $t->id, 'postUrl' => 'https://www.facebook.com/' . $p->id, 'text' => 'Hi group', 'status' => $status,
            'dueAt' => $when, 'sharedAt' => in_array($status, ['published', 'pending', 'declined'], true) ? $when : null, 'delete_status' => 'active']);
        $profile = fn (StudioPost $p, StudioPostTarget $t, string $status, Carbon $when) => StudioProfileShare::create(['usersId' => $u->id, 'postId' => $p->id, 'targetId' => $t->id,
            'brandId' => $anee->id, 'postUrl' => 'https://www.facebook.com/' . $p->id, 'caption' => 'Proud of this', 'status' => $status, 'dueAt' => $when,
            'sharedAt' => $status === 'shared' ? $when : null, 'delete_status' => 'active']);

        // Nov 18: all done
        $p18 = $this->makePost($u, $anee, 'published', '2026-11-18', ['caption' => 'How to plan your rice crop']);
        $t18 = $this->target($p18, $fb, 'published');
        $this->target($p18, $ig, 'published', ['scheduledAt' => $this->at('2026-11-18', '10:05:00')]);
        $this->target($p18, $ig, 'failed', ['delete_status' => 'deleted']);                           // a deleted target: left out
        $profile($p18, $t18, 'shared', $this->at('2026-11-18', '11:00:00'));
        $share($p18, $t18, $g1, 'published', $this->at('2026-11-18', '12:00:00'));
        $share($p18, $t18, $g2, 'declined', $this->at('2026-11-18', '13:00:00'));
        $gone = $this->makePost($u, $anee, 'failed', '2026-11-18', ['delete_status' => 'deleted']);       // a deleted post: left out
        $this->target($gone, $fb, 'failed');

        // Nov 19: done on purpose
        $p19 = $this->makePost($u, $anee, 'canceled', '2026-11-19');
        $this->target($p19, $fb, 'canceled');
        $p19b = $this->makePost($u, $anee, 'published', '2026-11-19', ['scheduledAt' => $this->at('2026-11-19', '08:00:00')]);
        $t19b = $this->target($p19b, $fb, 'published');
        $profile($p19b, $t19b, 'skipped', $this->at('2026-11-19', '09:00:00'));

        // Nov 20: mixed
        $p20 = $this->makePost($u, $anee, 'partial', '2026-11-20');
        $this->target($p20, $fb, 'published');
        $igFailed = $this->target($p20, $ig, 'failed', ['lastError' => 'The token expired.']);

        // Nov 21: waiting for the group admins
        $p21 = $this->makePost($u, $anee, 'published', '2026-11-21');
        $t21 = $this->target($p21, $fb, 'published');
        $share($p21, $t21, $g1, 'pending', $this->at('2026-11-21', '15:00:00'));

        // Nov 22: the profile share waits for the admin's OK
        $p22 = $this->makePost($u, $anee, 'published', '2026-11-22');
        $t22 = $this->target($p22, $fb, 'published');
        $profile($p22, $t22, 'review', $this->at('2026-11-22', '12:00:00'));

        // Nov 23: anee.io posted, John Tugare failed
        $this->target($this->makePost($u, $anee, 'published', '2026-11-23'), $fb, 'published');
        $this->target($this->makePost($u, $jt, 'failed', '2026-11-23', ['scheduledAt' => $this->at('2026-11-23', '18:00:00')]), $jtFb, 'failed');

        // Nov 24: posted; another admin's failed post on the same day does not count
        $this->target($this->makePost($u, $anee, 'published', '2026-11-24'), $fb, 'published');
        $other = $this->admin('other@example.test');
        $otherPost = $this->makePost($other, $anee, 'failed', '2026-11-24');
        $this->target($otherPost, $fb, 'failed');

        // Nov 25 (today): going out now
        $this->target($this->makePost($u, $anee, 'publishing', '2026-11-25', ['scheduledAt' => $this->at('2026-11-25', '09:55:00')]), $fb, 'publishing');

        // Nov 26: scheduled; Instagram at its own time on Nov 28
        $p26 = $this->makePost($u, $anee, 'scheduled', '2026-11-26', ['autoTime' => true]);
        $this->target($p26, $fb, 'scheduled');
        $igLater = $this->target($p26, $ig, 'scheduled', ['scheduledAt' => $this->at('2026-11-28', '20:00:00'), 'autoTime' => true]);

        // Nov 27: a draft with a time
        $p27 = $this->makePost($u, $anee, 'draft', '2026-11-27');
        $this->target($p27, $fb, 'draft', ['scheduledAt' => null]);

        // before the range
        $this->target($this->makePost($u, $anee, 'failed', '2026-11-10'), $fb, 'failed');

        return compact('u', 'anee', 'jt', 'fb', 'ig', 'p18', 'p20', 'igFailed', 'p21', 'p22', 'p26', 'igLater', 'p27', 'otherPost');
    }

    public function test_a_day_is_done_only_when_everything_on_it_is_finished(): void
    {
        $s = $this->seedWeeks();
        $data = $this->feed();
        $days = $data['days'];

        $this->assertSame(['2026-11-18', '2026-11-19', '2026-11-20', '2026-11-21', '2026-11-22', '2026-11-23', '2026-11-24', '2026-11-25', '2026-11-26', '2026-11-27', '2026-11-28'], array_keys($days));
        // posted, shared to the profile, in one group and declined by another: done
        $this->assertSame(['total' => 4, 'done' => 4, 'todo' => 0, 'needs' => 0, 'failed' => 0, 'state' => 'done'], $days['2026-11-18']);
        // canceled and skipped are finished too
        $this->assertSame('done', $days['2026-11-19']['state']);
        $this->assertSame(3, $days['2026-11-19']['done']);
        // one failed among posted ones: not done
        $this->assertSame(['total' => 2, 'done' => 1, 'todo' => 0, 'needs' => 0, 'failed' => 1, 'state' => 'attention'], $days['2026-11-20']);
        // waiting for the group admins is still in process
        $this->assertSame(['total' => 2, 'done' => 1, 'todo' => 1, 'needs' => 0, 'failed' => 0, 'state' => 'open'], $days['2026-11-21']);
        // waiting for the admin's OK needs the admin
        $this->assertSame(['total' => 2, 'done' => 1, 'todo' => 0, 'needs' => 1, 'failed' => 0, 'state' => 'attention'], $days['2026-11-22']);
        $this->assertSame('attention', $days['2026-11-23']['state']);
        $this->assertSame('open', $days['2026-11-25']['state'], 'posting now is in process');
        $this->assertSame(['total' => 1, 'done' => 0, 'todo' => 1, 'needs' => 0, 'failed' => 0, 'state' => 'open'], $days['2026-11-26']);
        $this->assertSame(['total' => 1, 'done' => 0, 'todo' => 0, 'needs' => 1, 'failed' => 0, 'state' => 'attention'], $days['2026-11-27'], 'a draft waits for the admin');
        $this->assertSame('open', $days['2026-11-28']['state'], 'the AI-picked Instagram time is on its own day');
    }

    public function test_each_event_carries_its_place_company_and_state(): void
    {
        $s = $this->seedWeeks();
        $events = collect($this->feed()['events'])->keyBy('id');

        $ig = $events['t' . $s['igFailed']->id];
        $this->assertSame('2026-11-20T10:00:00', $ig['start']);
        $this->assertSame('anee.io: ' . $s['p20']->excerpt(50), $ig['title']);
        $this->assertSame(['postId' => $s['p20']->id, 'brandId' => $s['anee']->id, 'company' => 'anee.io', 'kind' => 'target', 'place' => 'instagram',
            'status' => 'failed', 'state' => 'failed', 'label' => 'Failed', 'account' => 'anee.io IG', 'rank' => 0],
            array_intersect_key($ig['extendedProps'], array_flip(['postId', 'brandId', 'company', 'kind', 'place', 'status', 'state', 'label', 'account', 'rank'])));

        // the group shares of a post on a day are one event; its words say how each went
        $g = $events['g' . $s['p18']->id . '-2026-11-18'];
        $this->assertSame(['group', 'group', 2, 'done', 'mixed'], [$g['extendedProps']['kind'], $g['extendedProps']['place'], $g['extendedProps']['count'], $g['extendedProps']['state'], $g['extendedProps']['status']]);
        $this->assertSame('2 groups: 1 in the group, 1 declined by the group', $g['extendedProps']['label']);
        $this->assertStringContainsString('Farmers PH: In the group', $g['extendedProps']['detail']);
        $this->assertSame('2026-11-18T12:00:00', $g['start']);

        $wait = $events->first(fn ($e) => $e['extendedProps']['place'] === 'group' && $e['extendedProps']['postId'] === $s['p21']->id);
        $this->assertSame(['todo', 'Waiting for the group admins', 'Farmers PH'], [$wait['extendedProps']['state'], $wait['extendedProps']['label'], $wait['extendedProps']['account']]);

        $review = $events->first(fn ($e) => $e['extendedProps']['place'] === 'profile' && $e['extendedProps']['postId'] === $s['p22']->id);
        $this->assertSame(['needs', 'Waiting for your OK', '2026-11-22T12:00:00'], [$review['extendedProps']['state'], $review['extendedProps']['label'], $review['start']]);

        // an account at its own time, AI-picked
        $later = $events['t' . $s['igLater']->id];
        $this->assertSame(['2026-11-28T20:00:00', true, 'Scheduled'], [$later['start'], $later['extendedProps']['auto'], $later['extendedProps']['label']]);
        // a draft's target has no time: the post's
        $draft = $events->first(fn ($e) => $e['extendedProps']['postId'] === $s['p27']->id);
        $this->assertSame(['2026-11-27T10:00:00', 'needs', 'Draft: not scheduled'], [$draft['start'], $draft['extendedProps']['state'], $draft['extendedProps']['label']]);

        // deleted posts and targets, other admins' posts and days outside the range are not there
        $this->assertFalse($events->contains(fn ($e) => $e['extendedProps']['postId'] === $s['otherPost']->id));
        $this->assertSame(0, $events->filter(fn ($e) => str_starts_with($e['start'], '2026-11-10'))->count());
        $this->assertSame(1, $events->filter(fn ($e) => $e['extendedProps']['postId'] === $s['p18']->id && $e['extendedProps']['place'] === 'instagram')->count());
    }

    public function test_the_company_filter_decides_what_counts(): void
    {
        $s = $this->seedWeeks();

        $this->assertSame('attention', $this->feed()['days']['2026-11-23']['state']);
        $anee = $this->feed(['brand' => $s['anee']->id]);
        $this->assertSame(['total' => 1, 'done' => 1, 'todo' => 0, 'needs' => 0, 'failed' => 0, 'state' => 'done'], $anee['days']['2026-11-23'], 'only anee.io: its day is done');
        $jt = $this->feed(['brand' => $s['jt']->id]);
        $this->assertSame(['2026-11-23'], array_keys($jt['days']));
        $this->assertSame('attention', $jt['days']['2026-11-23']['state']);
        $this->assertSame([$s['jt']->id], collect($jt['events'])->pluck('extendedProps.brandId')->unique()->values()->all());
        // shares follow their post's company
        $this->assertSame([], collect($jt['events'])->whereIn('extendedProps.place', ['group', 'profile'])->all());
    }

    public function test_another_admins_posts_do_not_count(): void
    {
        $s = $this->seedWeeks();

        $this->assertSame(['total' => 1, 'done' => 1, 'todo' => 0, 'needs' => 0, 'failed' => 0, 'state' => 'done'], $this->feed()['days']['2026-11-24']);
        $theirs = $this->feed([], $this->admin('other@example.test'));
        $this->assertSame(['2026-11-24'], array_keys($theirs['days']));
        $this->assertSame('attention', $theirs['days']['2026-11-24']['state']);
        $this->assertSame([$s['otherPost']->id], collect($theirs['events'])->pluck('extendedProps.postId')->unique()->values()->all());
    }

    public function test_an_empty_range_bad_ranges_and_guests(): void
    {
        $this->assertSame(['events' => [], 'days' => []], $this->feed());
        $this->actingAs($this->admin())->getJson(route('studio-scheduler.data', ['start' => '2026-01-01', 'end' => '2026-12-31']))
            ->assertStatus(422)->assertJsonPath('success', false);
        $this->actingAs($this->admin())->getJson(route('studio-scheduler.data', ['start' => '2026-11-20', 'end' => '2026-11-10']))->assertStatus(422);
        auth()->logout();
        $this->get(route('studio-scheduler.data'))->assertRedirect();
    }

    public function test_every_place_and_company_has_readable_colours(): void
    {
        $places = StudioColors::places();
        foreach (['facebook', 'group', 'profile', 'fbprofile', 'instagram', 'youtube', 'tiktok', 'linkedin', 'pinterest', 'reddit', 'x', 'none'] as $key) {
            $this->assertArrayHasKey($key, $places);
        }
        foreach ($places as $key => $p) {
            $this->assertGreaterThanOrEqual(4.5, StudioColors::contrast($p['fill'], $p['ink']), $key . ': its words on its fill');
            $this->assertGreaterThanOrEqual(3, StudioColors::contrast($p['line'], '#ffffff'), $key . ': its stripe on white');
            $this->assertGreaterThanOrEqual(3, StudioColors::contrast($p['lineDark'], StudioColors::DARK_CARD), $key . ': its stripe in the dark');
        }
        // the hue is the one Studio already draws each platform in
        $this->assertSame(strtolower(config('studio.platforms.facebook.color')), $places['facebook']['color']);
        $this->assertSame(['Facebook groups', 'bx-group'], [$places['group']['label'], $places['group']['icon']]);
        $this->assertSame(['#ff4500', StudioColors::INK], [$places['reddit']['fill'], $places['reddit']['ink']], 'a light hue keeps its colour with the dark ink');
        $this->assertNotSame($places['facebook']['color'], $places['facebook']['fill'], 'white on Facebook blue fell short: the fill is a little deeper');

        // companies: their theme's main colour; one with no theme takes the fixed order
        $brands = StudioBrand::active()->ordered()->with('theme')->get();
        $new = StudioBrand::create(['brandKey' => 'newco', 'name' => 'New Co', 'sortOrder' => 99, 'delete_status' => 'active']);
        $brands = StudioBrand::active()->ordered()->with('theme')->get();
        $companies = StudioColors::companies($brands);
        $this->assertSame('#4a7c2a', $companies[$this->brand('aneeio')->id]['color']);
        $this->assertSame('#ffd84d', $companies[$this->brand('johntugare')->id]['color']); // the facets look's sun (2026-12-24)
        $this->assertSame(StudioColors::INK, $companies[$this->brand('johntugare')->id]['ink'], 'yellow takes the dark ink');
        $index = $brands->search(fn ($b) => $b->id === $new->id);
        $this->assertTrue($companies[$new->id]['fallback']);
        $this->assertSame(StudioColors::FALLBACK[$index % count(StudioColors::FALLBACK)], $companies[$new->id]['color']);
        foreach ($companies as $c) {
            $this->assertGreaterThanOrEqual(4.5, StudioColors::contrast($c['fill'], $c['ink']), $c['name']);
            $this->assertGreaterThanOrEqual(3, StudioColors::contrast($c['line'], '#ffffff'), $c['name']);
        }
    }

    public function test_the_page_has_the_colour_key_and_the_colour_map(): void
    {
        $this->seedWeeks();
        $res = $this->actingAs($this->admin())->get(route('studio-scheduler.index'))->assertOk();
        // 2026-12-16: the key is a menu in the toolbar (no "Colour by" switch: the item is the company's tint, its platforms tiles)
        $res->assertSee('Key')->assertDontSee('Colour by')->assertSee('All done')->assertSee('Facebook groups')->assertSee('Shared to my profile')
            ->assertSee('Friday Tech Tambayan')->assertSee('id="schLegend"', false);
        $page = $res->viewData('colors');
        $this->assertSame(StudioColors::places()['instagram'], $page['places']['instagram']);
        $this->assertSame('#4a7c2a', ((array) $page['companies'])[$this->brand('aneeio')->id]['color']);
        // the colours reach the script
        $res->assertSee('"places":', false)->assertSee('"lineDark":', false);
    }

    /**
     * 2026-12-16 (the user: "the scheduler module looks too cluttered please fix and make it look better"):
     * one toolbar over the calendar; the page lists only the posts that wait for the admin (failed, partly
     * published, newest first), in the toolbar's "need you" menu. 2026-12-18: drafts have their own page
     * (Studio > Drafts): the toolbar links it with their number, they are not in "need you" any more.
     */
    public function test_the_toolbar_lists_only_what_waits_for_the_admin(): void
    {
        $s = $this->seedWeeks();
        $res = $this->actingAs($this->admin())->get(route('studio-scheduler.index'))->assertOk();
        $posts = $res->viewData('posts');
        // Nov 23 John Tugare failed, Nov 20 partly published, Nov 10 failed; not the Nov 27 draft (Drafts),
        // not the published / scheduled ones, not another admin's, not deleted ones
        $this->assertSame(['failed', 'partial', 'failed'], $posts->pluck('status')->all());
        $this->assertSame($s['p20']->id, $posts[1]->id);
        $this->assertNotContains($s['otherPost']->id, $posts->pluck('id')->all());
        $this->assertNotContains($s['p27']->id, $posts->pluck('id')->all());
        $this->assertSame(1, $res->viewData('draftsCount'));
        $res->assertSee('3 need you')->assertSee('Failed, or partly posted')->assertSee('id="schDraftsBtn"', false)
            ->assertSee('id="schPrev"', false)->assertSee('id="schToday"', false)->assertSee('data-view="dayGridWeek"', false)
            ->assertSee('data-view="listWeek"', false)->assertSee('id="schBrands"', false)->assertSee('All companies');

        // nothing waiting: the menu is there but hidden
        StudioPost::query()->whereIn('status', ['failed', 'partial', 'draft'])->update(['status' => 'published']);
        $html = $this->actingAs($this->admin())->get(route('studio-scheduler.index'))->assertOk()->assertDontSee('data-post=', false)->getContent();
        $this->assertMatchesRegularExpression('/id="schNeedWrap"\s+hidden/', $html);
    }

    /**
     * 2026-12-16, the user: "in the group campaign, make sure that it also appears in the scheduler, then the
     * scheduled group shares will be removed to avoid cluttering". A campaign's shares of a day are one
     * "campaign" item (not group items of their posts); while it runs, each day still to come up to its end
     * day has an "up to N shares" item at the start of the sharing hours; a paused one has one item today;
     * the shares it took back (skipped, HELD) are not on the calendar.
     */
    public function test_a_group_campaign_is_on_the_calendar_as_its_own_days(): void
    {
        $s = $this->seedWeeks();
        $u = $s['u'];
        StudioShareSetting::for($u->id)->update(['dayStart' => '09:00', 'dayEnd' => '21:00']);
        $g = StudioFbGroup::active()->where('name', 'Farmers PH')->first();
        $g2 = StudioFbGroup::active()->where('name', 'Rice Growers')->first();
        $camp = StudioGroupCampaign::create(['usersId' => $u->id, 'brandId' => $s['anee']->id, 'name' => 'December push', 'status' => 'running',
            'groupMode' => 'pick', 'groupIds' => [$g->id, $g2->id], 'dailyMax' => 3, 'gapDays' => 2, 'startedAt' => $this->at('2026-11-24', '08:00:00'),
            'endsAt' => $this->at('2026-11-27', '23:59:59'), 'delete_status' => 'active']);
        $t18 = $s['p18']->targets()->where('platform', 'facebook')->first();
        $t21 = $s['p21']->targets()->first();
        $t22 = $s['p22']->targets()->first();
        $share = fn (StudioFbGroup $grp, StudioPostTarget $t, string $status, Carbon $when, array $over = []) => StudioGroupShare::create(array_merge(['usersId' => $u->id,
            'brandId' => $s['anee']->id, 'groupId' => $grp->id, 'postId' => $t->postId, 'targetId' => $t->id, 'postUrl' => 'https://www.facebook.com/' . $t->postId,
            'status' => $status, 'dueAt' => $when, 'sharedAt' => $status === 'published' ? $when : null, 'delete_status' => 'active'], $over));
        $share($g, $t18, 'published', $this->at('2026-11-24', '09:30:00'), ['campaignId' => $camp->id]);
        $share($g2, $t21, 'published', $this->at('2026-11-24', '11:00:00'), ['campaignId' => $camp->id]);
        $share($g, $t21, 'writing', $this->at('2026-11-25', '11:00:00'), ['campaignId' => $camp->id]);
        // a regular share the campaign took back when it started: gone; one skipped for its own reason: still there
        $share($g, $t21, 'skipped', $this->at('2026-11-26', '12:00:00'), ['errorCode' => StudioGroupCampaigns::HELD]);
        $share($g2, $t22, 'skipped', $this->at('2026-11-26', '13:00:00'), ['errorCode' => 'left_group']);

        $data = $this->feed();
        $events = collect($data['events'])->keyBy('id');
        $mine = $events->filter(fn ($e) => $e['extendedProps']['kind'] === 'campaign');
        $this->assertSame(['c' . $camp->id . '-2026-11-24', 'c' . $camp->id . '-2026-11-25', 'c' . $camp->id . '-2026-11-26', 'c' . $camp->id . '-2026-11-27'],
            $mine->keys()->sort()->values()->all(), 'its days, up to its end day');

        $done = $events['c' . $camp->id . '-2026-11-24'];
        $this->assertSame(['2026-11-24T09:30:00', 'anee.io: Campaign: December push', 'Campaign: December push'], [$done['start'], $done['title'], $done['extendedProps']['text']]);
        $this->assertSame(['group', 'done', true, 2, '2 groups: 2 in the group', 0, route('studio-group-campaign.index')],
            [$done['extendedProps']['place'], $done['extendedProps']['state'], $done['extendedProps']['posted'], $done['extendedProps']['count'],
                $done['extendedProps']['label'], $done['extendedProps']['postId'], $done['extendedProps']['url']]);
        $this->assertStringContainsString('Rice Growers: In the group', $done['extendedProps']['detail']);
        $this->assertSame(['todo', 'Writing the words', '2026-11-25T11:00:00'], [$events['c' . $camp->id . '-2026-11-25']['extendedProps']['state'],
            $events['c' . $camp->id . '-2026-11-25']['extendedProps']['label'], $events['c' . $camp->id . '-2026-11-25']['start']]);
        $next = $events['c' . $camp->id . '-2026-11-26'];
        $this->assertSame(['2026-11-26T09:00:00', 'todo', 'planned', 'Up to 3 group shares'], [$next['start'], $next['extendedProps']['state'], $next['extendedProps']['status'], $next['extendedProps']['label']]);

        // its shares are not group items of their posts; the held one is nowhere; the other skipped one stays
        $groups = collect($data['events'])->filter(fn ($e) => $e['extendedProps']['kind'] === 'group');
        $this->assertSame(['g' . $s['p18']->id . '-2026-11-18', 'g' . $s['p21']->id . '-2026-11-21', 'g' . $s['p22']->id . '-2026-11-26'], $groups->pluck('id')->sort()->values()->all());
        $this->assertSame(['done', false], [$groups->last()['extendedProps']['state'], $groups->last()['extendedProps']['posted']]);
        $this->assertSame(['total' => 3, 'done' => 1, 'todo' => 2, 'needs' => 0, 'failed' => 0, 'state' => 'open'], $data['days']['2026-11-26']);

        // another company: not there
        $this->assertSame([], collect($this->feed(['brand' => $s['jt']->id])['events'])->where('extendedProps.kind', 'campaign')->all());

        // paused: no days to come; today, a "Paused" item when it made no share today
        $camp->update(['status' => 'paused']);
        $ids = collect($this->feed()['events'])->where('extendedProps.kind', 'campaign')->pluck('id')->sort()->values()->all();
        $this->assertSame(['c' . $camp->id . '-2026-11-24', 'c' . $camp->id . '-2026-11-25'], $ids);
        StudioGroupShare::where('campaignId', $camp->id)->where('status', 'writing')->update(['status' => 'skipped', 'errorCode' => StudioGroupCampaigns::HELD]);
        $paused = collect($this->feed()['events'])->firstWhere('id', 'c' . $camp->id . '-2026-11-25');
        $this->assertSame(['2026-11-25T09:00:00', 'paused', 'Paused: no group shares until you resume it'], [$paused['start'], $paused['extendedProps']['status'], $paused['extendedProps']['label']]);

        // ended: only what it shared
        $camp->update(['status' => 'ended', 'endedAt' => now()]);
        $this->assertSame(['c' . $camp->id . '-2026-11-24'], collect($this->feed()['events'])->where('extendedProps.kind', 'campaign')->pluck('id')->values()->all());
    }

    /**
     * 2026-12-16, the user: "have filters by default to hide failed or greyed out or done". The page's "Show"
     * menu starts with all three off (the script hides them); each done item says whether it went out.
     */
    public function test_done_items_say_whether_they_went_out_and_the_show_menu_starts_off(): void
    {
        $s = $this->seedWeeks();
        $events = collect($this->feed()['events']);
        $posted = fn ($id) => $events->firstWhere('id', $id)['extendedProps']['posted'];
        $done = $events->where('extendedProps.state', 'done');
        $this->assertTrue($done->every(fn ($e) => array_key_exists('posted', $e['extendedProps'])));
        $this->assertTrue($posted('g' . $s['p18']->id . '-2026-11-18'), 'one in the group, one declined: it went out');
        $this->assertSame([true, false], [
            $done->first(fn ($e) => $e['extendedProps']['place'] === 'profile' && $e['extendedProps']['status'] === 'shared')['extendedProps']['posted'],
            $done->first(fn ($e) => $e['extendedProps']['place'] === 'profile' && $e['extendedProps']['status'] === 'skipped')['extendedProps']['posted'],
        ]);
        $this->assertFalse($done->first(fn ($e) => $e['extendedProps']['status'] === 'canceled')['extendedProps']['posted']);

        $html = $this->actingAs($this->admin())->get(route('studio-scheduler.index'))->assertOk()
            ->assertSee('id="schShowMenu"', false)->assertSee('Hiding done, greyed out and failed posts')->getContent();
        foreach (['posted', 'stopped', 'failed'] as $k) {
            $this->assertMatchesRegularExpression('/<input class="form-check-input" type="checkbox" data-show="' . $k . '">/', $html, $k . ' starts off');
        }
    }

    /** The Sharer extension's "set it up first" note comes once for the Facebook profile and Reddit. */
    public function test_the_extension_set_up_note_comes_once_for_both_platforms(): void
    {
        $this->account('fbprofile', ['brandId' => $this->brand('johntugare')->id, 'name' => 'John Tugare', 'externalId' => 'fbp-1']);
        $this->account('reddit', ['brandId' => $this->brand('aneeio')->id, 'name' => 'u/aneeio', 'externalId' => 'rd-1']);
        $html = $this->actingAs($this->admin())->get(route('studio-scheduler.index'))->assertOk()
            ->assertSee('Posts to your Facebook profile and Reddit go out through the DS AXIS Facebook Sharer extension')->getContent();
        $this->assertSame(1, substr_count($html, 'go out through the DS AXIS Facebook Sharer extension'));
    }
}
