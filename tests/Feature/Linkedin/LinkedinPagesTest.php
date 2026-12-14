<?php

namespace Tests\Feature\Linkedin;

use App\Models\LinkedinActivity;
use App\Models\LinkedinCampaign;
use App\Models\LinkedinComment;
use App\Models\LinkedinPost;
use App\Models\LinkedinProspect;
use App\Models\LinkedinSetting;
use App\Services\Linkedin\LinkedinExtension;

class LinkedinPagesTest extends LinkedinTestCase
{
    // 2026-12-15: Campaigns and Engage are flows now (their old addresses go to Flows).
    public const PAGES = ['linkedin.index', 'linkedin-flows.index', 'linkedin-flows.review', 'linkedin-prospects.index', 'linkedin-messages.index',
        'linkedin-comments.index', 'linkedin-settings.index'];

    private function someData(): void
    {
        $id = $this->admin()->id;
        $note = $this->template('invite_note', 'Hi {first_name}!', 'Short note');
        $campaign = $this->campaign(['inviteTemplateId' => $note->id]);
        LinkedinProspect::create(['usersId' => $id, 'campaignId' => $campaign->id, 'profileId' => 'ACoAAAaaaaaaaaa1', 'fullName' => 'Maria <b>Santos</b>',
            'headline' => 'Owner', 'status' => 'invited', 'invitedAt' => LinkedinSetting::now(), 'delete_status' => 'active']);
        $post = LinkedinPost::create(['usersId' => $id, 'source' => 'linkedin', 'body' => "Hello\nworld", 'status' => 'published', 'publishedAt' => LinkedinSetting::now(),
            'activityUrn' => 'urn:li:activity:1', 'reactionsCount' => 5, 'commentsCount' => 1, 'autoReply' => true, 'delete_status' => 'active']);
        LinkedinComment::create(['usersId' => $id, 'postId' => $post->id, 'commentUrn' => 'urn:li:comment:(urn:li:activity:1,1)', 'authorName' => 'Ana',
            'body' => 'Nice', 'status' => 'held', 'replyText' => 'Thanks Ana!', 'delete_status' => 'active']);
        LinkedinActivity::log($id, 'invite_sent', 'Connect request sent to Maria Santos', ['campaignId' => $campaign->id]);
        // Into Flows, as the 2026-12-15 migration moves every campaign (and Engage's settings).
        \App\Services\Linkedin\Flows\LinkedinFlowConversion::run();
    }

    public function test_every_page_renders_for_the_admin(): void
    {
        $this->settings();
        $this->someData();
        foreach (self::PAGES as $route) {
            $this->actingAs($this->admin())->get(route($route))->assertOk()->assertSee('id="li"', false);
        }
        // The campaign's flow and the comment flow open in the builder.
        $flow = \App\Models\LinkedinFlow::where('kind', 'people')->firstOrFail();
        $this->actingAs($this->admin())->get(route('linkedin-flows.edit', ['id' => $flow->id]))->assertOk()->assertSee('Restaurant owners');
        $this->actingAs($this->admin())->get($this->postsFlowUrl())->assertOk()->assertSee('Comments and answers');

        // The sidebar: Dashboard, Flows, Prospects, Messages, Comments, Settings; no Campaigns or Engage.
        $html = $this->actingAs($this->admin())->get(route('linkedin.index'))->getContent();
        $at = [];
        foreach (['linkedin.index', 'linkedin-flows.index', 'linkedin-prospects.index', 'linkedin-messages.index', 'linkedin-comments.index', 'linkedin-settings.index'] as $r) {
            $pos = strpos($html, 'href="' . route($r) . '"');
            $this->assertNotFalse($pos, $r . ' in the sidebar');
            $at[] = $pos;
        }
        $sorted = $at;
        sort($sorted);
        $this->assertSame($sorted, $at, 'the sidebar order');
        $this->assertStringNotContainsString('href="' . url('/linkedin-campaigns') . '"', $html);
        $this->assertStringNotContainsString('href="' . url('/linkedin-engage') . '"', $html);
    }

    public function test_the_old_campaigns_and_engage_pages_go_to_flows(): void
    {
        $this->settings();
        foreach (['/linkedin-campaigns', '/linkedin-campaigns-data', '/linkedin-engage', '/linkedin-engage-data'] as $old) {
            $this->actingAs($this->admin())->get($old)->assertRedirect(route('linkedin-flows.index'));
        }
        $this->actingAs($this->admin())->get(route('linkedin-campaigns.index'))->assertRedirect(route('linkedin-flows.index'));
        $this->actingAs($this->admin())->get(route('linkedin-engage.index'))->assertRedirect(route('linkedin-flows.index'));
    }

    public function test_pages_render_before_anything_is_set_up(): void
    {
        foreach (self::PAGES as $route) {
            $this->actingAs($this->admin())->get(route($route))->assertOk();
        }
        $this->assertSame(1, LinkedinSetting::count(), 'the settings row is made on first visit');
    }

    public function test_the_pages_need_a_signed_in_admin(): void
    {
        foreach (array_merge(self::PAGES, ['linkedin.data', 'linkedin-flows.data', 'linkedin-flows.comments-data', 'linkedin-prospects.data', 'linkedin-comments.data']) as $route) {
            $this->get(route($route))->assertRedirect(route('login'));
        }
        $this->post(route('linkedin-settings.token'))->assertRedirect(route('login'));
    }

    public function test_data_endpoints_answer_with_the_admins_own_rows(): void
    {
        $this->settings();
        $this->someData();
        $other = $this->admin('other@example.test');
        LinkedinCampaign::create(['usersId' => $other->id, 'name' => 'Not mine', 'status' => 'active', 'searchUrl' => 'https://www.linkedin.com/search/results/people/', 'delete_status' => 'active']);
        $admin = $this->admin();

        $this->actingAs($admin)->getJson(route('linkedin.data'))->assertOk()
            ->assertJsonPath('data.kpis.invites', 1)->assertJsonPath('data.kpis.pending', 1)
            ->assertJsonPath('data.funnel.0.invited', 1)->assertJsonCount(6, 'data.trend.series');
        $flows = collect($this->actingAs($admin)->getJson(route('linkedin-flows.data'))->assertOk()->json('data.flows'));
        $this->assertSame(['people', 'posts'], $flows->pluck('kind')->sort()->values()->all(), 'the campaign and the comment flow; not the other admin\'s');
        $this->assertSame(1, $flows->firstWhere('kind', 'people')['inFlow'], 'Maria, waiting for her answer');
        $this->actingAs($admin)->getJson(route('linkedin-prospects.data', ['draw' => 1, 'start' => 0, 'length' => 25]))->assertOk()
            ->assertJsonPath('recordsTotal', 1)->assertJsonPath('data.0.statusLabel', 'Invited');
        $this->actingAs($admin)->getJson(route('linkedin-comments.data'))->assertOk()->assertJsonPath('data.counts.review', 1)
            ->assertJsonPath('data.comments.0.replyText', 'Thanks Ana!');
    }

    public function test_posting_is_gone_and_the_comments_page_switches_answers_per_post(): void
    {
        // 2026-12-02: posts are made in Studio's scheduler; LinkedIn keeps answering their comments.
        foreach (['linkedin-posts.index', 'linkedin-posts.save', 'linkedin-oauth.start', 'linkedin-settings.disconnect'] as $gone) {
            $this->assertFalse(\Illuminate\Support\Facades\Route::has($gone), $gone);
        }
        $this->settings();
        $this->someData();
        $post = LinkedinPost::first();
        $this->actingAs($this->admin())->get(route('linkedin-comments.index'))->assertOk()
            ->assertSee('Your posts')->assertSee('data-autoreply="' . $post->id . '"', false)->assertSee(route('studio-scheduler.index'), false);
        $this->actingAs($this->admin())->get(route('linkedin-settings.index'))->assertOk()->assertDontSee('Posting to LinkedIn');

        $this->actingAs($this->admin())->postJson(route('linkedin-comments.autoreply'), ['id' => $post->id, 'on' => 0])->assertOk()->assertSee('left alone');
        $this->assertFalse((bool) $post->fresh()->autoReply);
        $other = $this->admin('other@example.test');
        $this->actingAs($other)->postJson(route('linkedin-comments.autoreply'), ['id' => $post->id, 'on' => 1])->assertNotFound();
        $this->assertFalse((bool) $post->fresh()->autoReply);
    }

    public function test_a_flows_search_must_be_a_linkedin_people_search(): void
    {
        $this->settings();
        $admin = $this->admin();
        $id = $this->actingAs($admin)->postJson(route('linkedin-flows.create'), ['starter' => 'search'])->assertOk()->json('data.id');
        $graph = \App\Services\Linkedin\Flows\LinkedinFlowStarters::graph('search');
        $save = function (array $start, string $name = 'Bakeries') use ($admin, $id, $graph) {
            $graph['steps'][0]['data'] = array_merge($graph['steps'][0]['data'], $start);

            return $this->actingAs($admin)->postJson(route('linkedin-flows.save'), ['id' => $id, 'name' => $name, 'graph' => json_encode($graph)]);
        };

        foreach (['https://evil.example/search/results/people/' => 'not a LinkedIn people search',
            'https://www.linkedin.com/sales/search/people?query=x' => 'Sales Navigator'] as $url => $says) {
            $res = $save(['searchMode' => 'url', 'searchUrl' => $url])->assertOk();
            $this->assertStringContainsString($says, $res->json('data.errors.0.message'), $url);
            $this->assertSame(0, LinkedinCampaign::count(), 'no search record for a search that cannot be read');
        }
        $this->actingAs($admin)->postJson(route('linkedin-flows.switch'), ['id' => $id, 'on' => 1])->assertStatus(422);

        $save(['searchMode' => 'url', 'searchUrl' => 'https://www.linkedin.com/search/results/people/?geoUrn=%5B%22103121230%22%5D&keywords=bakery%20owner'])
            ->assertOk()->assertJsonPath('data.errors', []);
        $save(['searchMode' => 'builder', 'searchKeywords' => 'bakery', 'searchTitle' => 'Owner OR Founder', 'searchNetwork' => ['S', 'O'], 'maxProspects' => 100], 'Built')
            ->assertOk()->assertJsonPath('data.errors', []);

        $built = LinkedinCampaign::sole();
        $this->assertSame('Built', $built->name);
        $this->assertSame($id, (int) $built->flowId);
        $this->assertStringStartsWith('https://www.linkedin.com/search/results/people/?keywords=bakery&titleFreeText=Owner%20OR%20Founder', $built->searchUrl);
        $this->assertStringContainsString('network=' . rawurlencode('["S","O"]'), $built->searchUrl);
        $this->assertSame(100, (int) $built->maxProspects);
        $this->assertSame('paused', $built->status, 'the flow is off, so the search waits');
    }

    public function test_a_new_extension_key_replaces_the_old_one(): void
    {
        $this->settings();
        $old = $this->agentKey;
        $new = $this->actingAs($this->admin())->postJson(route('linkedin-settings.token'))->assertOk()->json('data.token');

        $this->assertStringStartsWith('lia_', $new);
        $this->postJson('/api/linkedin/v1/next', [], ['Authorization' => 'Bearer ' . $old, 'Accept' => 'application/json'])->assertStatus(401);
        $this->postJson('/api/linkedin/v1/next', [], ['Authorization' => 'Bearer ' . $new, 'Accept' => 'application/json'])->assertOk();
        $this->assertNotSame($new, LinkedinSetting::first()->agentTokenHash);
    }

    public function test_the_extension_download_carries_this_servers_address(): void
    {
        $this->assertSame("// Written by DS AXIS when this copy was downloaded.\nself.AXIS_DEFAULTS = {\"serverUrl\":\"https://axis.example.com\"};\n",
            LinkedinExtension::config('https://axis.example.com/'));
        if (! class_exists(\ZipArchive::class)) {
            $this->markTestSkipped('No zip extension here.');
        }
        $path = LinkedinExtension::zip('https://axis.example.com');
        $zip = new \ZipArchive();
        $zip->open($path);
        $this->assertNotFalse($zip->locateName('ds-axis-linkedin-assistant/manifest.json'));
        $this->assertNotFalse($zip->locateName('ds-axis-linkedin-assistant/linkedin.js'));
        // 1.4.0: it learns how LinkedIn's own comment box posts (observe.js in the page, relay.js to the extension)
        $manifest = json_decode((string) $zip->getFromName('ds-axis-linkedin-assistant/manifest.json'), true);
        $scripts = collect($manifest['content_scripts'] ?? []);
        $this->assertSame('MAIN', $scripts->firstWhere('js', ['observe.js'])['world'] ?? null);
        $this->assertNotNull($scripts->firstWhere('js', ['relay.js']));
        $this->assertNotFalse($zip->locateName('ds-axis-linkedin-assistant/observe.js'));
        $this->assertNotFalse($zip->locateName('ds-axis-linkedin-assistant/relay.js'));
        $this->assertStringContainsString("task.type === 'comment_post' && state.learnedComment", (string) $zip->getFromName('ds-axis-linkedin-assistant/background.js'));
        $this->assertStringContainsString('https://axis.example.com', (string) $zip->getFromName('ds-axis-linkedin-assistant/config.js'));
        $zip->close();
        @unlink($path);
    }
}
