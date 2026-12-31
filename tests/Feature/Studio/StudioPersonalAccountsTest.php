<?php

namespace Tests\Feature\Studio;

use App\Models\LinkedinComment;
use App\Models\LinkedinPost;
use App\Models\LinkedinSetting;
use App\Models\StudioAccount;
use App\Models\StudioBrand;
use App\Models\StudioSetting;
use App\Models\StudioVoiceSample;
use App\Models\User;
use App\Services\Studio\Platforms\StudioPlatforms;
use App\Services\Studio\StudioVoice;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;

/**
 * Each admin's own personal account (2026-12-31, the owner: "if someone logs in like a different admin
 * user ... [another admin] logs in, in the studio settings, [they] should be able to connect [their] own account in
 * linkedin and facebook instead of john Tugare (so maybe instead of John Tugare in the settings, let's
 * rename that to personal account)").
 *
 * The John Tugare brand becomes the first admin's (admin@themesbrand.com) personal account; every other
 * admin gets one of their own on Studio > Settings, and sees the companies and their own personal account
 * only. A personal LinkedIn profile other than the first admin's is never put on the companies, and the
 * AI writer's notes (Studio > My writing) are each admin's own. Mira and John are made-up admins here.
 */
class StudioPersonalAccountsTest extends StudioTestCase
{
    private function john(): User
    {
        return $this->admin('admin@themesbrand.com');
    }

    private function mira(): User
    {
        $mira = $this->admin('mira@example.test');
        $mira->forceFill(['name' => 'Mira Santos'])->save();

        return $mira;
    }

    /** The migration again, now that the first admin is there: John Tugare becomes theirs. */
    private function migrate(): void
    {
        (require base_path('database/migrations/2026_12_31_300000_studio_personal_accounts.php'))->up();
        StudioSetting::forget();
    }

    private function connected(StudioBrand $b, string $platform, string $externalId, User $by): StudioAccount
    {
        return StudioAccount::create(['usersId' => $by->id, 'brandId' => $b->id, 'platform' => $platform, 'externalId' => $externalId,
            'name' => $platform . ' ' . $externalId, 'accessToken' => 'token-' . $externalId, 'status' => 'connected', 'connectedAt' => now(), 'delete_status' => 'active']);
    }

    public function test_the_first_admin_keeps_john_tugare_and_another_admin_gets_a_personal_account_of_their_own(): void
    {
        $john = $this->john();
        StudioSetting::put('voice.notes', '- Opens with a question.');
        StudioSetting::put('voice.commentNotes', '- Says salamat po.');
        $this->migrate();
        $mira = $this->mira();

        $jt = $this->brand('johntugare');
        $this->assertSame($john->id, $jt->ownerId);
        $this->assertSame('- Opens with a question.', StudioVoice::notes($john->id)['text'], 'the notes everyone shared became the first admin\'s');
        $this->assertSame('- Says salamat po.', StudioVoice::commentNotes($john->id)['text']);
        $this->assertNull(StudioVoice::notes($mira->id));

        $res = $this->actingAs($mira)->get(route('studio-settings.index'))->assertOk()->assertSee('Personal account')->assertSee('Mira Santos');
        $mine = StudioBrand::where('ownerId', $mira->id)->firstOrFail();
        $this->assertSame(['personal-' . $mira->id, 'Mira Santos', ['fbprofile', 'instagram', 'linkedin']], [$mine->brandKey, $mine->name, $mine->platformKeys()]);
        $this->assertTrue($mine->isPersonal());
        $keys = $res->viewData('brands')->pluck('brandKey')->all();
        $this->assertContains('personal-' . $mira->id, $keys);
        $this->assertContains('aneeio', $keys, 'the companies are every admin\'s');
        $this->assertNotContains('johntugare', $keys, 'never another admin\'s personal account');

        $this->actingAs($mira)->get(route('studio-settings.index'))->assertOk();
        $this->assertSame(1, StudioBrand::where('ownerId', $mira->id)->count(), 'made once');

        $keys = $this->actingAs($john)->get(route('studio-settings.index'))->assertOk()->viewData('brands')->pluck('brandKey')->all();
        $this->assertContains('johntugare', $keys);
        $this->assertNotContains('personal-' . $mira->id, $keys);
        $this->assertSame(1, StudioBrand::where('ownerId', $john->id)->count(), 'John Tugare is the first admin\'s personal account: no second one');
    }

    public function test_another_admins_personal_account_is_out_of_reach_and_a_personal_account_stays(): void
    {
        $john = $this->john();
        $this->migrate();
        $mira = $this->mira();
        $jt = $this->brand('johntugare');
        $johnsProfile = $this->connected($jt, 'fbprofile', 'me', $john);

        $this->actingAs($mira)->postJson(route('studio-settings.account'), ['action' => 'disconnect', 'id' => $johnsProfile->id])->assertStatus(404);
        $this->actingAs($mira)->postJson(route('studio-settings.account'), ['action' => 'add', 'brand' => $jt->id, 'platform' => 'fbprofile'])->assertStatus(422);
        $this->actingAs($mira)->postJson(route('studio-settings.brand'), ['action' => 'delete', 'id' => $jt->id])->assertStatus(404);
        $this->assertSame('active', $johnsProfile->fresh()->delete_status);

        $this->actingAs($mira)->get(route('studio-settings.index'))->assertOk();
        $mine = StudioBrand::where('ownerId', $mira->id)->firstOrFail();
        $this->actingAs($mira)->postJson(route('studio-settings.account'), ['action' => 'add', 'brand' => $mine->id, 'platform' => 'fbprofile'])->assertOk();
        $hers = StudioAccount::active()->where('brandId', $mine->id)->where('platform', 'fbprofile')->firstOrFail();
        $this->assertSame($mira->id, (int) $hers->usersId);
        $this->actingAs($mira)->postJson(route('studio-settings.brand'), ['action' => 'delete', 'id' => $mine->id])->assertStatus(422)
            ->assertJsonPath('message', 'Your personal account stays: disconnect its accounts instead, or untick the platforms it posts to.');

        // Page growth: her own profile and the companies' pages, never John's own profile
        $page = $this->connected($this->brand(), 'facebook', 'page-1', $john);
        $ids = collect($this->actingAs($mira)->getJson(route('studio-growth.data'))->assertOk()->json('data.accounts'))->pluck('id')->all();
        $this->assertContains($hers->id, $ids);
        $this->assertContains($page->id, $ids);
        $this->assertNotContains($johnsProfile->id, $ids);
        $this->assertContains($johnsProfile->id, collect($this->actingAs($john)->getJson(route('studio-growth.data'))->json('data.accounts'))->pluck('id')->all());
    }

    public function test_a_personal_linkedin_profile_stays_on_its_own_personal_account(): void
    {
        $john = $this->john();
        $this->migrate();
        $mira = $this->mira();
        $this->actingAs($mira)->get(route('studio-settings.index'))->assertOk();
        $mine = StudioBrand::where('ownerId', $mira->id)->firstOrFail();

        // the first admin's LinkedIn: every company posts on it, as before
        StudioPlatforms::shareAccount($this->connected($this->brand('johntugare'), 'linkedin', 'john-member', $john));
        $this->assertTrue(StudioAccount::active()->where('brandId', $this->brand('aneeio')->id)->where('externalId', 'john-member')->exists());
        $this->assertFalse(StudioAccount::active()->where('brandId', $mine->id)->where('platform', 'linkedin')->exists(), 'never on another admin\'s personal account');

        // hers: on her personal account only
        $hers = $this->connected($mine, 'linkedin', 'mira-member', $mira);
        StudioPlatforms::shareAccount($hers);
        $this->assertSame([$mine->id], StudioAccount::active()->where('externalId', 'mira-member')->pluck('brandId')->map(fn ($v) => (int) $v)->all());

        // a new company that posts to LinkedIn gets the first admin's, never hers
        $this->actingAs($mira)->postJson(route('studio-settings.brand'), ['action' => 'save', 'name' => 'Mira Bakes', 'platformsField' => 1, 'platforms' => ['linkedin']])->assertOk();
        $bakes = StudioBrand::where('name', 'Mira Bakes')->firstOrFail();
        $this->assertSame(['john-member'], StudioAccount::active()->where('brandId', $bakes->id)->pluck('externalId')->all());

        // disconnecting the companies' LinkedIn leaves hers
        $this->actingAs($john)->postJson(route('studio-settings.account'), ['action' => 'disconnect', 'id' => StudioAccount::active()->where('brandId', $this->brand('aneeio')->id)->where('platform', 'linkedin')->value('id')])->assertOk();
        $this->assertFalse(StudioAccount::active()->where('externalId', 'john-member')->exists());
        $this->assertSame('active', $hers->fresh()->delete_status);

        $this->app('linkedin');
        $this->actingAs($mira)->get(route('studio-settings.index'))->assertOk()->assertSee('Your own LinkedIn profile, for your personal posts only');
    }

    public function test_each_admins_writing_is_learned_on_its_own(): void
    {
        $john = $this->john();
        $mira = $this->mira();
        foreach (['Real talk: soil first, then seeds, then water early in the morning.', 'Tanong ko lang: sino dito nag-try na ng drip irrigation this season?', 'Last na: salamat sa lahat ng nag-comment kahapon, babasahin ko lahat.'] as $t) {
            StudioVoice::addManual($john->id, null, null, $t);
        }
        foreach (['Bake day today: three loaves, one burnt, two perfect for the shop.', 'Who else checks the oven every five minutes? Guilty, every single time.', 'New flavour next week: ube cheese, tell me what you think.'] as $t) {
            StudioVoice::addManual($mira->id, null, null, $t);
        }
        StudioSetting::put('ai.claude.key', 'sk-ant-test', true);
        Http::fake(['api.anthropic.com/*' => Http::sequence()
            ->push(['content' => [['type' => 'text', 'text' => '- Farm talk.']], 'stop_reason' => 'end_turn'])
            ->push(['content' => [['type' => 'text', 'text' => '- Bakery talk.']], 'stop_reason' => 'end_turn'])]);

        $this->assertTrue(StudioVoice::learnIfDue());
        $this->assertSame('- Farm talk.', StudioVoice::notes($john->id)['text']);
        $this->assertSame('- Bakery talk.', StudioVoice::notes($mira->id)['text']);
        Http::assertSent(fn (Request $r) => str_contains($r['messages'][0]['content'], 'ube cheese') && ! str_contains($r['messages'][0]['content'], 'drip irrigation'));
        $this->assertSame(['- Bakery talk.'], array_values(array_filter([$this->actingAs($mira)->getJson(route('studio-writing.data'))->json('data.notes.text')])));
    }

    public function test_a_linkedin_reply_in_my_own_words_teaches_the_ai_on_my_personal_account(): void
    {
        foreach (['2026_11_28_100000_create_linkedin_module_tables', '2026_12_02_100000_add_linkedin_engage_services', '2026_12_02_300000_create_linkedin_contacts',
            '2026_12_02_500000_add_invite_ai_to_linkedin_campaigns', '2026_12_02_600000_add_agent_comment_seen_to_linkedin_settings', '2026_12_02_700000_add_message_ai_to_linkedin_campaigns',
            '2026_12_03_100000_add_messages_enabled_to_linkedin_settings', '2026_12_08_100000_create_linkedin_engage_replies', '2026_12_09_200000_linkedin_engage_replies_ten_days',
            '2026_12_14_170000_create_linkedin_flows', '2026_12_14_170100_create_linkedin_my_stats', '2026_12_14_170200_fold_linkedin_campaigns_and_engage_into_flows',
            '2026_12_29_500000_create_fb_comments_tables', '2026_12_31_200000_linkedin_comments_manager'] as $m) {
            (require base_path('database/migrations/' . $m . '.php'))->up();
        }
        LinkedinComment::forgetManagerReady();
        $this->john();
        $this->migrate();
        $mira = $this->mira();
        $this->actingAs($mira)->get(route('studio-settings.index'))->assertOk();
        $mine = StudioBrand::where('ownerId', $mira->id)->firstOrFail();
        LinkedinSetting::forAdmin($mira->id);
        $post = LinkedinPost::create(['usersId' => $mira->id, 'source' => 'linkedin', 'body' => 'We opened a second bakery branch today.', 'status' => 'published',
            'publishedAt' => now(), 'activityUrn' => 'urn:li:activity:777', 'autoReply' => true, 'delete_status' => 'active']);
        $c = LinkedinComment::create(['usersId' => $mira->id, 'postId' => $post->id, 'commentUrn' => 'urn:li:comment:(urn:li:activity:777,1)', 'authorName' => 'Mara Cruz',
            'body' => 'Congrats! Where is the new one?', 'status' => 'held', 'replyText' => 'Thank you, Mara!', 'aiDraft' => 'Thank you, Mara!', 'delete_status' => 'active']);

        $this->actingAs($mira)->postJson(route('linkedin-comments.action'), ['id' => $c->id, 'action' => 'approve', 'replyText' => 'Salamat, Mara! Sa Marikina, near the market. Visit us!'])
            ->assertOk()->assertJsonPath('data.learned', true);
        $s = StudioVoiceSample::active()->where('source', 'comment')->firstOrFail();
        $this->assertSame([$mira->id, $mine->id, 'linkedin'], [(int) $s->usersId, (int) $s->brandId, $s->platform]);
        $this->assertStringContainsString('Comment by Mara: Congrats! Where is the new one?', (string) $s->context);
        $this->assertStringContainsString('Sa Marikina, near the market', StudioVoice::commentBlock($mira->id, 'linkedin'));
        $this->assertStringNotContainsString('Sa Marikina', StudioVoice::commentBlock($mira->id), 'Facebook replies get Facebook examples');

        $c2 = LinkedinComment::create(['usersId' => $mira->id, 'postId' => $post->id, 'commentUrn' => 'urn:li:comment:(urn:li:activity:777,2)', 'authorName' => 'Leo',
            'body' => 'Nice!', 'status' => 'held', 'replyText' => 'Thanks, Leo!', 'aiDraft' => 'Thanks, Leo!', 'delete_status' => 'active']);
        $this->actingAs($mira)->postJson(route('linkedin-comments.action'), ['id' => $c2->id, 'action' => 'approve', 'replyText' => 'Thanks, Leo!'])
            ->assertOk()->assertJsonPath('data.learned', false);
        $this->assertSame(1, StudioVoiceSample::active()->where('source', 'comment')->count(), 'the AI\'s words as they are: nothing to learn');
    }
}
