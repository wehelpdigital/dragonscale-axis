<?php

namespace Tests\Feature\Linkedin;

use App\Models\LinkedinEngagement;
use App\Models\LinkedinSetting;
use App\Services\Linkedin\LinkedinExtension;

/**
 * 2026-12-02: LinkedIn kept refusing the extension's comments ("Couldn't
 * comment on this post") while the admin could comment by hand. The extension
 * (1.4.1) watches the admin's own comment and copies LinkedIn's way; what it
 * saw is kept here and shown on LinkedIn > Engage (copied, or the request's
 * shape to send for a fix, never the words).
 */
class LinkedinCommentLearningTest extends LinkedinTestCase
{
    private function refused(): LinkedinEngagement
    {
        return LinkedinEngagement::create(['usersId' => $this->admin()->id, 'activityUrn' => 'urn:li:activity:7533296108765360128', 'postText' => str_repeat('text ', 20),
            'postedAt' => LinkedinSetting::now()->subHour(), 'status' => 'skipped', 'commentText' => 'Nice!', 'delete_status' => 'active',
            'lastError' => "LinkedIn would not take a comment on this post (Couldn't comment on this post. Please try again. [400]; tried activity:7533296108765360128)."]);
    }

    public function test_the_engage_page_asks_for_one_comment_by_hand_after_a_refusal(): void
    {
        $this->settings(['agentVersion' => '1.3.2']);
        $this->refused();

        $this->actingAs($this->admin())->get(route('linkedin-engage.index'))->assertOk()
            ->assertSee('LinkedIn refused 1 comment from the extension.')
            ->assertSee('Extension ' . LinkedinExtension::version() . " types each comment into LinkedIn's own comment box", false);
    }

    public function test_what_the_extension_saw_is_kept_and_shown_without_any_words(): void
    {
        $this->agentVersion = '1.5.0';
        $this->settings(['agentVersion' => '1.5.0']);
        $this->refused();
        $seen = ['path' => '/flagship-web/rsc-action/actions/server-request?sduiid=com.linkedin.sdui.comments.create', 'method' => 'POST', 'status' => 200,
            'contentType' => 'application/json', 'headerNames' => ['x-li-track', 'content-type'], 'copied' => false, 'typed' => true,
            'body' => '{"requestId":"com.linkedin.sdui.comments.create","payload":{"threadUrn":"urn:li:activity:7533296108765360128","text":"{{TEXT}}"}}', 'page' => '/feed/'];

        $this->agent('POST', '/api/linkedin/v1/seen', ['seen' => ['path' => 'https://evil.example/x']])->assertStatus(422);
        $this->agent('POST', '/api/linkedin/v1/seen', ['seen' => $seen])->assertOk();

        $kept = LinkedinSetting::first()->agentCommentSeen;
        $this->assertSame([$seen['path'], 200, false, true], [$kept['path'], $kept['status'], $kept['copied'], $kept['typed']]);
        $this->actingAs($this->admin())->get(route('linkedin-engage.index'))->assertOk()
            ->assertSee('The extension saw your comment but could not copy')
            ->assertSee('/flagship-web/rsc-action/actions/server-request', false)
            ->assertSee('com.linkedin.sdui.comments.create', false)
            ->assertSee('id="liCopySeen"', false);

        // copied: comments go out LinkedIn's way
        $this->agent('POST', '/api/linkedin/v1/seen', ['seen' => ['copied' => true, 'status' => 201] + $seen])->assertOk();
        $this->actingAs($this->admin())->get(route('linkedin-engage.index'))->assertOk()
            ->assertSee('The extension knows how LinkedIn posts a comment')
            ->assertDontSee('could not copy');
    }

    public function test_the_extension_watches_linkedins_own_comment_box(): void
    {
        $dir = LinkedinExtension::folder();
        $observe = file_get_contents($dir . '/observe.js');
        $this->assertStringContainsString("input.clone().text()", $observe, 'a Request body is copied before LinkedIn sends it');
        $this->assertStringContainsString('carriesTyped(raw)', $observe, 'a comment is recognised by what was typed, whatever the address');
        $this->assertStringContainsString("'{{TEXT}}'", $observe);
        $background = file_get_contents($dir . '/background.js');
        $this->assertStringContainsString("axis(await getState(), 'POST', '/seen', { seen })", $background);
        $this->assertSame('1.5.1', LinkedinExtension::version());
        // 1.5.1: the post's page it opened for a comment is closed once the step is over
        $this->assertStringContainsString('if (closeAfter) await closeWorkerTab(closeAfter);', $background);
        $this->assertStringContainsString('if (workerTabId !== tabId) return;', $background, "only the extension's own tab is ever closed");
        // 1.5.0: the comment is typed into LinkedIn's own comment box on the post's page
        $this->assertStringContainsString("tab = await openInWorker(state, 'https://www.linkedin.com/feed/update/' + task.payload.activityUrn + '/')", $background);
        $linkedin = file_get_contents($dir . '/linkedin.js');
        $this->assertStringContainsString('async function commentViaPage(p, text)', $linkedin);
        $this->assertStringContainsString("if (e.code !== 'no_comment_box') throw e;", $linkedin, 'a refusal in the box is never sent again another way');
    }
}
