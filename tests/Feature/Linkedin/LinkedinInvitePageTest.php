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
        $task = $this->nextTask();
        $this->assertSame('invite', $task['type']);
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
        $this->assertSame('Connect request sent to Maria Santos (from their profile page)', LinkedinActivity::where('type', 'invite_sent')->value('summary'));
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
        $this->agentVersion = '1.6.0';
        $task = $this->inviteTask(false);
        $this->report($task['id'], false, [], ['code' => 'rate_limited',
            'message' => 'LinkedIn says: too many requests. From their profile page: no Connect button was found on it.']);

        $s = LinkedinSetting::first();
        $this->assertTrue($s->pausedUntil->gt(LinkedinSetting::now()));
        $this->assertStringContainsString('refused the connect request both ways', (string) $s->pauseReason);
        $this->assertStringContainsString('From their profile page: no Connect button', (string) $s->agentMessage);
    }

    public function test_the_extension_asks_for_both_ways_in_its_own_code(): void
    {
        $bg = (string) file_get_contents(resource_path('linkedin-extension/background.js'));
        $page = (string) file_get_contents(resource_path('linkedin-extension/linkedin.js'));
        $this->assertStringContainsString("task.type === 'invite'", $bg);
        $this->assertStringContainsString("type: 'invite_page'", $bg);
        $this->assertStringContainsString('invite_page: invitePage', $page);
        $this->assertSame(\App\Services\Linkedin\LinkedinPlanner::INVITE_PAGE_VERSION, \App\Services\Linkedin\LinkedinExtension::version());
    }
}
