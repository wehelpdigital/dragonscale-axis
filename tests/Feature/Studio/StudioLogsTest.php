<?php

namespace Tests\Feature\Studio;

use App\Models\StudioAccount;
use App\Models\StudioBrand;
use App\Models\StudioFbGroup;
use App\Models\StudioGroupShare;
use App\Models\StudioPost;
use App\Models\StudioPostTarget;
use App\Models\StudioProfileShare;
use App\Models\User;
use Illuminate\Support\Str;

/**
 * 2026-12-08: "have a scheduler logs module where it lists not only the posts
 * but the shares history and i can click these so that i can check where it is
 * posted in the groups." Studio > Logs (StudioLogsController) lists every post
 * on every platform, every profile share and every group share, newest first,
 * the admin's own rows only, each with the link to where it is.
 */
class StudioLogsTest extends StudioTestCase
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

    private function group(User $u, StudioBrand $b, string $name): StudioFbGroup
    {
        $slug = Str::slug($name);

        return StudioFbGroup::create(['usersId' => $u->id, 'brandId' => $b->id, 'name' => $name, 'url' => 'https://www.facebook.com/groups/' . $slug . '/',
            'fbGroupId' => $slug, 'status' => 'active', 'membership' => 'member', 'delete_status' => 'active']);
    }

    private function gShare(User $u, StudioFbGroup $g, StudioPost $p, string $status, array $over = []): StudioGroupShare
    {
        return StudioGroupShare::create(array_merge(['usersId' => $u->id, 'brandId' => $g->brandId, 'groupId' => $g->id, 'postId' => $p->id,
            'postUrl' => 'https://www.facebook.com/111_' . $p->id, 'text' => 'Sharing this with the group', 'status' => $status, 'delete_status' => 'active'], $over));
    }

    private function logs(array $query = [], ?User $as = null): array
    {
        return $this->actingAs($as ?? $this->admin())->getJson(route('studio-logs.data', $query))->assertOk()->assertJsonPath('success', true)->json('data');
    }

    private function item(array $d, string $key): ?array
    {
        return collect($d['items'])->firstWhere('key', $key);
    }

    /** anee.io: 4 posts that count (and a draft and an old one that do not), 2 profile shares, 5 group shares. */
    private function seedLogs(User $u): array
    {
        $anee = $this->brand('aneeio');
        $acc = $this->account('facebook', ['brandId' => $anee->id, 'name' => 'anee.io Page']);

        $up = $this->makePost($u, $anee, ['status' => 'scheduled', 'scheduledAt' => $this->at('+1 day'), 'publishedAt' => null]);
        $tUp = $this->fbTarget($up, $acc, ['status' => 'scheduled', 'externalId' => null, 'externalUrl' => null, 'publishedAt' => null]);
        $draft = $this->makePost($u, $anee, ['status' => 'draft', 'scheduledAt' => null, 'publishedAt' => null]);
        $this->fbTarget($draft, $acc, ['status' => 'draft', 'externalId' => null, 'externalUrl' => null, 'publishedAt' => null]);
        $p3 = $this->makePost($u, $anee, ['caption' => 'How to plan your rice crop']);
        $t3 = $this->fbTarget($p3, $acc, ['metrics' => ['likes' => 20, 'comments' => 5, 'shares' => 2, 'views' => 400], 'metricsAt' => $this->at('-1 hour')]);
        $p5 = $this->makePost($u, $anee, ['status' => 'failed', 'publishedAt' => null]);
        $t5 = $this->fbTarget($p5, $acc, ['status' => 'failed', 'externalId' => null, 'externalUrl' => null, 'publishedAt' => null, 'lastError' => 'The Page token expired.']);
        $p4 = $this->makePost($u, $anee, ['scheduledAt' => $this->at('-5 days'), 'publishedAt' => $this->at('-5 days')]);
        $t4 = $this->fbTarget($p4, $acc);
        $old = $this->makePost($u, $anee, ['scheduledAt' => $this->at('-40 days'), 'publishedAt' => $this->at('-40 days')]);
        // its numbers were read today: it is still 40 days old
        $tOld = $this->fbTarget($old, $acc, ['metrics' => ['likes' => 1], 'metricsAt' => $this->at('-1 hour')]);

        $ps1 = StudioProfileShare::create(['usersId' => $u->id, 'postId' => $p3->id, 'targetId' => $t3->id, 'brandId' => $anee->id, 'postUrl' => $t3->externalUrl,
            'caption' => 'Proud of this one', 'status' => 'shared', 'sharedAt' => $this->at('-1 day'), 'permalink' => 'https://www.facebook.com/me/posts/9',
            'metrics' => ['reactions' => 4, 'comments' => 1], 'delete_status' => 'active']);
        $ps2 = StudioProfileShare::create(['usersId' => $u->id, 'postId' => $p4->id, 'targetId' => $t4->id, 'brandId' => $anee->id, 'postUrl' => $t4->externalUrl,
            'caption' => 'Look at this', 'status' => 'review', 'dueAt' => $this->at('+1 hour'), 'delete_status' => 'active']);

        $g1 = $this->group($u, $anee, 'Farmers PH');
        $g2 = $this->group($u, $anee, 'Rice Growers');
        $gs1 = $this->gShare($u, $g1, $p3, 'published', ['targetId' => $t3->id, 'sharedAt' => $this->at('-2 days'), 'publishedAt' => $this->at('-2 days'),
            'permalink' => 'https://www.facebook.com/groups/farmers-ph/posts/77', 'metrics' => ['reactions' => 12, 'comments' => 3, 'day' => ['1' => ['reactions' => 5]]]]);
        $gs2 = $this->gShare($u, $g2, $p3, 'pending', ['targetId' => $t3->id, 'sharedAt' => $this->at('-1 day')]);
        $gs3 = $this->gShare($u, $g2, $p3, 'declined', ['targetId' => $t3->id, 'sharedAt' => $this->at('-4 days'), 'lastError' => 'The group admins declined it.']);
        $gs4 = $this->gShare($u, $g1, $p3, 'review', ['targetId' => $t3->id, 'dueAt' => $this->at('+2 hours')]);
        $gs5 = $this->gShare($u, $g1, $p3, 'published', ['targetId' => $t3->id, 'sharedAt' => $this->at('-3 days'), 'publishedAt' => $this->at('-3 days'), 'permalink' => 'javascript:alert(1)']);

        return compact('anee', 'acc', 'tUp', 't3', 't5', 'tOld', 'ps1', 'ps2', 'g1', 'g2', 'gs1', 'gs2', 'gs3', 'gs4', 'gs5');
    }

    public function test_the_page_opens_from_the_sidebar_and_needs_a_login(): void
    {
        $this->getJson(route('studio-logs.data'))->assertStatus(401);
        $this->get(route('studio-logs.index'))->assertRedirect();

        $this->actingAs($this->admin())->get(route('studio-logs.index', ['type' => 'group']))->assertOk()
            ->assertSee('STUDIO_LOGS', false)->assertSee('lgList', false)
            ->assertSee('studio-app/js/studio-logs.js', false)->assertSee('studio-app/css/studio-logs.css', false)
            ->assertSee('anee.io')->assertSee('John Tugare')->assertSee('Dragon Scale Games')
            ->assertSee('studio-logs-data', false)->assertSee('"type":"group"', false)
            ->assertSee(route('studio-logs.index'), false)->assertSee('Logs');
    }

    public function test_posts_profile_shares_and_group_shares_are_one_list_newest_first_with_where_they_are(): void
    {
        $u = $this->admin();
        $s = $this->seedLogs($u);
        $d = $this->logs(['brand' => $s['anee']->id]);

        $this->assertSame(['all' => 11, 'post' => 4, 'profile' => 2, 'group' => 5], $d['counts']);
        $this->assertSame(11, $d['total']);
        $this->assertFalse($d['hasMore']);
        // what is on its way first (tomorrow's post), then the newest that went out
        $this->assertSame(['post:' . $s['tUp']->id, 'group:' . $s['gs4']->id, 'profile:' . $s['ps2']->id], array_slice(array_column($d['items'], 'key'), 0, 3));
        $this->assertNull($this->item($d, 'post:' . $s['tOld']->id), 'a 40-day-old post is not in 30 days because its numbers were read today');
        $this->assertSame([], collect($d['items'])->where('status', 'draft')->all());

        // a Page post: the post on Facebook, its numbers
        $p = $this->item($d, 'post:' . $s['t3']->id);
        $this->assertSame(['https://www.facebook.com/111_' . $s['t3']->postId, 'Open the post on Facebook Page', 'done', 'anee.io'], [$p['url'], $p['urlLabel'], $p['state'], $p['brand']]);
        $this->assertSame(['views' => 400, 'reactions' => 20, 'comments' => 5, 'shares' => 2], $p['numbers']);
        $this->assertStringContainsString('anee.io Page', $p['title']);
        $this->assertStringContainsString('#page', $p['flows']);
        $this->assertSame('The Page token expired.', $this->item($d, 'post:' . $s['t5']->id)['error']);
        $this->assertSame(['postId' => $s['t5']->postId, 'targetId' => $s['t5']->id, 'ext' => false], $this->item($d, 'post:' . $s['t5']->id)['failed']);

        // a group share in the group: the post in the group, then the group and the Page post
        $g = $this->item($d, 'group:' . $s['gs1']->id);
        $this->assertSame(['Farmers PH', 'https://www.facebook.com/groups/farmers-ph/posts/77', 'Open the post in the group', 'In the group', 'done'],
            [$g['title'], $g['url'], $g['urlLabel'], $g['statusLabel'], $g['state']]);
        $this->assertSame(['Open the group', 'Open the Page post'], array_column($g['links'], 'label'));
        $this->assertSame('https://www.facebook.com/groups/farmers-ph/', $g['links'][0]['url']);
        $this->assertSame(['reactions' => 12, 'comments' => 3], $g['numbers']);
        $this->assertSame('Sharing this with the group', $g['text']);
        $this->assertStringContainsString('#groups', $g['flows']);

        // waiting for the group admins: no post link yet, so the group itself
        $w = $this->item($d, 'group:' . $s['gs2']->id);
        $this->assertSame(['https://www.facebook.com/groups/rice-growers/', 'Open the group', 'upcoming'], [$w['url'], $w['urlLabel'], $w['state']]);
        $this->assertSame('The group admins declined it.', $this->item($d, 'group:' . $s['gs3']->id)['error']);
        // not out yet: nothing to open
        $this->assertNull($this->item($d, 'group:' . $s['gs4']->id)['url']);
        // only web addresses are links
        $this->assertNull($this->item($d, 'group:' . $s['gs5']->id)['url']);

        // the profile share: my profile post and the Page post
        $pr = $this->item($d, 'profile:' . $s['ps1']->id);
        $this->assertSame(['https://www.facebook.com/me/posts/9', 'Open my profile post', ['reactions' => 4, 'comments' => 1]], [$pr['url'], $pr['urlLabel'], $pr['numbers']]);
        $this->assertSame(['Open the Page post'], array_column($pr['links'], 'label'));
    }

    public function test_the_filters_narrow_the_list_and_the_counts(): void
    {
        $u = $this->admin();
        $s = $this->seedLogs($u);
        $jt = $this->makePost($u, $this->brand('johntugare'), ['publishedAt' => $this->at('-1 day')]);
        $this->fbTarget($jt, $this->account('facebook', ['brandId' => $this->brand('johntugare')->id, 'externalId' => 'jt-page']));

        $this->assertSame(12, $this->logs()['total']);
        $this->assertSame(11, $this->logs(['brand' => $s['anee']->id])['total']);

        $g = $this->logs(['brand' => $s['anee']->id, 'type' => 'group']);
        $this->assertSame(5, $g['total']);
        $this->assertSame(['group'], collect($g['items'])->pluck('type')->unique()->values()->all());
        $this->assertSame(11, $g['counts']['all'], 'the type chips keep their counts');

        $bad = $this->logs(['brand' => $s['anee']->id, 'status' => 'problem']);
        $this->assertEqualsCanonicalizing(['post:' . $s['t5']->id, 'group:' . $s['gs3']->id], array_column($bad['items'], 'key'));
        $this->assertSame(['all' => 2, 'post' => 1, 'profile' => 0, 'group' => 1], $bad['counts']);

        // tomorrow's post, the two waiting for my OK and the one waiting for the group admins
        $this->assertSame(4, $this->logs(['brand' => $s['anee']->id, 'status' => 'upcoming'])['total']);

        $rice = $this->logs(['brand' => $s['anee']->id, 'q' => 'Rice Growers']);
        $this->assertEqualsCanonicalizing(['group:' . $s['gs2']->id, 'group:' . $s['gs3']->id], array_column($rice['items'], 'key'));

        // a longer time brings the old post back
        $this->assertNotNull($this->item($this->logs(['brand' => $s['anee']->id, 'days' => 90]), 'post:' . $s['tOld']->id));
        // only the last 7 days, and what is on its way
        $this->assertSame(11, $this->logs(['brand' => $s['anee']->id, 'days' => 7])['total']);
    }

    public function test_another_admins_posts_and_shares_are_not_listed(): void
    {
        $me = $this->admin();
        $s = $this->seedLogs($me);
        $other = $this->admin('other@example.test');
        $op = $this->makePost($other, $s['anee'], ['caption' => 'Theirs']);
        $this->fbTarget($op, $s['acc']);
        $og = $this->group($other, $s['anee'], 'Their Group');
        $theirs = $this->gShare($other, $og, $op, 'published', ['sharedAt' => $this->at('-1 day'), 'permalink' => 'https://www.facebook.com/groups/their-group/posts/1']);

        $mine = $this->logs();
        $this->assertSame(11, $mine['total']);
        $this->assertNull($this->item($mine, 'group:' . $theirs->id));

        $t = $this->logs([], $other);
        $this->assertSame(['all' => 2, 'post' => 1, 'profile' => 0, 'group' => 1], $t['counts']);
    }

    public function test_a_long_history_comes_in_pages(): void
    {
        $u = $this->admin();
        $acc = $this->account('facebook');
        for ($i = 0; $i < 53; $i++) {
            $this->fbTarget($this->makePost($u, $this->brand(), ['publishedAt' => $this->at('-' . ($i + 1) . ' hours')]), $acc);
        }

        $one = $this->logs();
        $this->assertSame([50, 53, true], [count($one['items']), $one['total'], $one['hasMore']]);
        $two = $this->logs(['page' => 2]);
        $this->assertSame([3, false], [count($two['items']), $two['hasMore']]);
        $this->assertSame([], array_intersect(array_column($one['items'], 'key'), array_column($two['items'], 'key')));
    }
}
