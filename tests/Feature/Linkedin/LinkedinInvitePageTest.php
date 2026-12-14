<?php

namespace Tests\Feature\Linkedin;

use App\Models\LinkedinActivity;
use App\Models\LinkedinProspect;
use App\Models\LinkedinSetting;

/**
 * 2026-12-02: "it paused and said - Send a connect request: LinkedIn says: too
 * many requests. however i can still connect manually." Extension 1.6.0 then
 * presses Connect on the person's profile page (a tab opened for it, closed
 * after). DS AXIS records how the request went, and tells an older extension
 * to update.
 */
class LinkedinInvitePageTest extends LinkedinTestCase
{
    private function inviteTask(bool $withNote = true): array
    {
        $this->settings(['commentsEnabled' => false]);
        $note = $withNote ? $this->template('invite_note', 'Hi {first_name}!') : null;
        $campaign = $this->campaign(['inviteTemplateId' => $note?->id, 'searchExhausted' => true]);
        LinkedinProspect::create(['usersId' => $this->admin()->id, 'campaignId' => $campaign->id, 'profileId' => 'ACoAAPage000001',
            'publicId' => 'maria-santos', 'firstName' => 'Maria', 'lastName' => 'Santos', 'status' => 'new', 'delete_status' => 'active']);
        // Since 2026-12-15 the campaign is a search flow and the request is its Connect step.
        \App\Services\Linkedin\Flows\LinkedinFlowConversion::run();
        $this->openPlan();
        $task = $this->taskOf('invite');
        $this->assertSame('invite', $task['type']);
        $this->assertArrayHasKey('flowActionId', $task['payload']);
        // what the extension needs to open their profile page
        $this->assertSame('maria-santos', $task['payload']['publicId']);

        return $task;
    }

    public function test_a_request_sent_from_the_profile_page_is_recorded_with_its_note(): void
    {
        $this->agentVersion = '1.6.0';
        $task = $this->inviteTask();
        $this->report($task['id'], true, ['invitationId' => null, 'via' => 'page', 'withoutNote' => false]);

        $p = LinkedinProspect::first();
        $this->assertSame(['invited', 'Hi Maria!', 'Sent from their profile page'], [$p->status, $p->inviteNote, $p->statusNote]);
        $this->assertSame('Connect request sent to Maria Santos (LinkedIn flow, from their profile page)', LinkedinActivity::where('type', 'invite_sent')->value('summary'));
    }

    public function test_linkedin_sending_it_at_once_without_the_note_is_recorded_so(): void
    {
        $this->agentVersion = '1.6.0';
        $task = $this->inviteTask();
        $this->report($task['id'], true, ['via' => 'page', 'withoutNote' => true]);

        $p = LinkedinProspect::first();
        $this->assertSame(['invited', null, 'Sent without a note, from their profile page'], [$p->status, $p->inviteNote, $p->statusNote]);
    }

    public function test_an_older_extension_is_told_to_update_when_linkedin_says_too_many_requests(): void
    {
        $this->agentVersion = '1.5.1';
        $task = $this->inviteTask(false);
        $this->report($task['id'], false, [], ['code' => 'rate_limited', 'message' => 'LinkedIn says: too many requests.']);

        $s = LinkedinSetting::first();
        $this->assertTrue($s->pausedUntil->gt(LinkedinSetting::now()));
        $this->assertStringContainsString('Extension 1.6.0 then presses Connect on their profile page instead', (string) $s->pauseReason);
        $this->assertLessThanOrEqual(255, mb_strlen((string) $s->pauseReason));
        // the person is free again for the next try
        $this->assertSame(['new', null], [LinkedinProspect::first()->status, LinkedinProspect::first()->lockedUntil]);
    }

    public function test_when_both_ways_are_refused_it_rests_and_says_so(): void
    {
        $this->agentVersion = '1.6.1';
        $task = $this->inviteTask(false);
        $this->report($task['id'], false, [], ['code' => 'rate_limited',
            'message' => 'LinkedIn’s own Connect button was refused too: "Unable to send invitation. Please try again later."']);

        $s = LinkedinSetting::first();
        $this->assertTrue($s->pausedUntil->gt(LinkedinSetting::now()));
        $this->assertStringContainsString('refused the connect request both ways', (string) $s->pauseReason);
        $this->assertStringContainsString('"Unable to send invitation. Please try again later."', (string) $s->pauseReason);
    }

    public function test_when_the_profile_page_could_not_be_used_the_pause_says_what_the_extension_saw(): void
    {
        // 2026-12-02: LinkedIn's invite box opened, but inside a shadow root extension 1.6.0 did not look in,
        // and the pause said LinkedIn had refused both ways.
        $this->agentVersion = '1.6.1';
        $task = $this->inviteTask(false);
        $this->report($task['id'], false, [], ['code' => 'rate_limited', 'message' => 'LinkedIn says: too many requests. From their profile page: '
            . 'the Send button in LinkedIn’s invite box could not be pressed: its box says "Add a note to your invitation?", buttons: Dismiss, Send invitation (greyed out).']);

        $s = LinkedinSetting::first();
        $this->assertTrue($s->pausedUntil->gt(LinkedinSetting::now()));
        $this->assertStringNotContainsString('refused the connect request both ways', (string) $s->pauseReason);
        $this->assertStringStartsWith('LinkedIn said too many requests. Their profile page did not work either: the Send button', (string) $s->pauseReason);
        $this->assertStringContainsString('Send invitation (greyed out)', (string) $s->pauseReason);
        $this->assertLessThanOrEqual(255, mb_strlen((string) $s->pauseReason));
        $this->assertSame(['new', null], [LinkedinProspect::first()->status, LinkedinProspect::first()->lockedUntil]);

        // the page way tried first (for 12 hours after a "too many requests"): its problem comes first in the message
        LinkedinSetting::first()->update(['pausedUntil' => null, 'pauseReason' => null, 'nextActionAt' => null]);
        $task = $this->nextTask();
        $this->report($task['id'], false, [], ['code' => 'rate_limited',
            'message' => 'From their profile page: no Connect button was found on it. LinkedIn says: too many requests.']);
        $this->assertSame('LinkedIn said too many requests. Their profile page did not work either: no Connect button was found on it', LinkedinSetting::first()->pauseReason);
    }

    public function test_the_extension_asks_for_both_ways_in_its_own_code(): void
    {
        $bg = (string) file_get_contents(resource_path('linkedin-extension/background.js'));
        $page = (string) file_get_contents(resource_path('linkedin-extension/linkedin.js'));
        $this->assertStringContainsString("task.type === 'invite'", $bg);
        $this->assertStringContainsString("type: 'invite_page'", $bg);
        $this->assertStringContainsString('invite_page: invitePage', $page);
        // 1.6.1: LinkedIn's invite box is looked for inside shadow roots (#interop-outlet) and frames too
        $this->assertStringContainsString('chrome.dom.openOrClosedShadowRoot', $page);
        // 1.6.2: when LinkedIn's box asks for a note, it is "Send without a note" ("it should not send a note")
        $this->assertStringContainsString("const send = enabled(button(/^send without (a )?note$/i))", $page);
        $this->assertStringNotContainsString('typeInto(field, note)', $page);
        $this->assertStringNotContainsString('add a (free )?note', $page);
        $this->assertTrue(version_compare(\App\Services\Linkedin\LinkedinExtension::version(), '1.6.1', '>='));
        $this->assertTrue(version_compare(\App\Services\Linkedin\LinkedinExtension::version(), \App\Services\Linkedin\LinkedinPlanner::INVITE_PAGE_VERSION, '>='));
    }
}
