<?php

namespace Tests\Feature\Crm;

use App\Modules\Crm\Models\CrmActivity;
use App\Modules\Crm\Models\CrmContact;
use App\Modules\Crm\Models\CrmContactLead;
use App\Modules\Crm\Models\CrmTag;
use App\Modules\Crm\Services\Crm;
use App\Modules\Crm\Services\CrmCollector;
use App\Modules\OutreachEngine\Models\OutreachEmailLog;
use App\Modules\OutreachEngine\Models\OutreachLead;
use App\Modules\OutreachEngine\Models\OutreachSuppression;
use Carbon\Carbon;

/**
 * Lead Finder's live emails come into the CRM by themselves (2027-01-02): the owner asked for
 * "all the real emails with or without results from the flows ... that includes those at least
 * opened the emails ... by company (tagged) ... tag them as leads as well".
 */
class CrmCollectorTest extends CrmTestCase
{
    private function contactOf(string $email): ?CrmContact
    {
        return CrmContact::where('email', mb_strtolower($email))->first();
    }

    public function test_an_opened_a_replied_and_a_delivered_address_come_in_a_fresh_one_and_a_bounce_do_not(): void
    {
        $tg = $this->company('touristguideph', 'TouristGuide PH');

        $opened = $this->lead(1, ['aiSearchNote' => 'Contact person: Ms. Lorna Dela Cruz (owner) | found on the website']);
        $this->sent($opened, 1, ['openedAt' => Carbon::now()->subHours(20), 'lastOpenedAt' => Carbon::now()->subHours(2), 'openCount' => 3,
            'companyId' => $tg->id, 'mailbox' => 'c' . $tg->id]);

        $replied = $this->lead(2);
        $this->sent($replied, 2);
        $this->reply($replied, ['subject' => 'Re: Your listing']);

        $delivered = $this->lead(3); // "with or without results": 4 days and no bounce
        $this->sent($delivered, 4);

        $fresh = $this->lead(4); // sent yesterday: not known yet whether it bounces
        $this->sent($fresh, 1);

        $bounced = $this->lead(5, ['outreachStatus' => OutreachLead::OUTREACH_BOUNCED]);
        $this->sent($bounced, 5, ['status' => OutreachEmailLog::STATUS_BOUNCED, 'bouncedAt' => Carbon::now()->subDays(5)]);

        $never = $this->lead(6, ['outreachStatus' => OutreachLead::OUTREACH_UNCONTACTED]); // never emailed, not checked

        $out = $this->collect();
        $this->assertTrue($out['done']);
        $this->assertSame(3, $out['added']);

        $a = $this->contactOf($opened->email);
        $this->assertNotNull($a);
        $this->assertSame('opened', $a->emailStatus);
        $this->assertSame(3, (int) $a->opens);
        $this->assertSame(1, (int) $a->emailsSent);
        $this->assertSame(['Lorna', 'Dela Cruz'], [$a->firstName, $a->lastName]);
        $this->assertSame('Lagoon Resort 1', $a->businessName);
        $this->assertSame('Bauang', $a->town);
        $this->assertSame(CrmContact::SOURCE_LEAD_FINDER, $a->source);
        $this->assertSame(['touristguideph'], $a->businessKeys()); // the company the email was for
        $lead = CrmTag::where('tagKey', CrmTag::LEAD)->firstOrFail();
        $this->assertSame([(int) $lead->id], $a->tagIds());
        $this->assertTrue(CrmContactLead::where('contactId', $a->id)->where('leadId', $opened->id)->exists());
        $this->assertTrue($a->isLive());
        $this->assertStringContainsString('opened a flow email', (string) CrmActivity::where('contactId', $a->id)->where('type', 'created')->value('title'));

        $b = $this->contactOf($replied->email);
        $this->assertSame('replied', $b->emailStatus);
        $this->assertSame(1, (int) $b->replies);
        // the main mailbox with no company: the setting's company (John Tugare)
        $this->assertSame(['johntugare'], $b->businessKeys());

        $c = $this->contactOf($delivered->email);
        $this->assertSame('delivered', $c->emailStatus);
        $this->assertFalse($c->isLive());

        $this->assertNull($this->contactOf($fresh->email));
        $this->assertNull($this->contactOf($bounced->email));
        $this->assertNull($this->contactOf($never->email));

        // a later run: nothing new, nothing made twice
        $this->assertSame(0, $this->collect()['added']);
        $this->assertSame(3, CrmContact::count());

        // the fresh one's email is 4 days old now, without a bounce
        $this->travel(3)->days();
        $out = $this->collect();
        $this->assertSame(1, $out['added']);
        $this->assertSame('delivered', $this->contactOf($fresh->email)->emailStatus);
    }

    public function test_an_address_on_several_leads_is_one_contact_with_every_company(): void
    {
        $tg = $this->company('touristguideph', 'TouristGuide PH');
        $anee = $this->company('anee', 'anee.io');
        $one = $this->lead(1, ['email' => 'Sales@SharedResort.test']);
        $two = $this->lead(2, ['email' => 'sales@sharedresort.test', 'businessName' => 'Shared Resort Annex']);
        $this->sent($one, 5, ['companyId' => $tg->id, 'mailbox' => 'c' . $tg->id]);
        $this->sent($two, 5, ['companyId' => $anee->id, 'mailbox' => 'c' . $anee->id, 'openedAt' => Carbon::now()->subDays(4)]);

        $this->collect();

        $this->assertSame(1, CrmContact::count());
        $c = $this->contactOf('sales@sharedresort.test');
        $this->assertSame('opened', $c->emailStatus);
        $this->assertEqualsCanonicalizing(['touristguideph', 'anee'], $c->businessKeys());
        $this->assertSame(2, CrmContactLead::where('contactId', $c->id)->count());
        $this->assertSame(2, (int) $c->emailsSent);
    }

    public function test_the_do_not_email_list_comes_in_marked_and_a_later_bounce_marks_a_contact_bounced(): void
    {
        $stopped = $this->lead(1);
        $this->sent($stopped, 1, ['openedAt' => Carbon::now()->subHours(3)]);
        $this->suppress($stopped->email);

        $live = $this->lead(2);
        $this->sent($live, 1, ['openedAt' => Carbon::now()->subHours(3)]);

        $this->collect();

        $s = $this->contactOf($stopped->email);
        $this->assertTrue((bool) $s->doNotEmail);
        $this->assertStringContainsString('do-not-email list', $s->doNotEmailWhy);

        // switched off: the ones who asked to stop stay out
        Crm::saveSettings(['collectStopped' => false]);
        $other = $this->lead(3);
        $this->sent($other, 1, ['openedAt' => Carbon::now()->subHours(1)]);
        $this->suppress($other->email, OutreachSuppression::REASON_SPAM);
        $this->collect();
        $this->assertNull($this->contactOf($other->email));

        // the live one bounces on the next email: its status says so and it cannot be emailed
        $this->travel(1)->hours();
        $this->sent($live, 0, ['status' => OutreachEmailLog::STATUS_BOUNCED, 'bouncedAt' => Carbon::now()]);
        $this->collect();
        $l = $this->contactOf($live->email);
        $this->assertSame('bounced', $l->emailStatus);
        $this->assertNotNull(\App\Modules\Crm\Services\CrmContacts::whyNot($l));
    }

    public function test_a_contact_added_by_hand_is_kept_up_to_date_but_its_own_details_stay(): void
    {
        $lead = $this->lead(1, ['email' => 'owner@handadded.test', 'businessName' => 'What Lead Finder calls it']);
        $c = $this->contact(['email' => 'owner@handadded.test', 'firstName' => 'Nilo', 'businessName' => 'My own name for it']);
        $this->assertSame('unknown', $c->fresh()->emailStatus);

        $this->sent($lead, 1, ['openedAt' => Carbon::now()->subHour()]);
        $this->collect();

        $c = $c->fresh();
        $this->assertSame(1, CrmContact::count());
        $this->assertSame('opened', $c->emailStatus);
        $this->assertSame('My own name for it', $c->businessName);
        $this->assertSame(CrmContact::SOURCE_MANUAL, $c->source);
        $this->assertSame([], $c->tagIds()); // the Lead tag is for the ones Lead Finder brings in
    }

    public function test_the_settings_decide_who_comes_in(): void
    {
        Crm::saveSettings(['collectDelivered' => false, 'tagLead' => false, 'noCompanyBusiness' => '']);
        $delivered = $this->lead(1);
        $this->sent($delivered, 6);
        $opened = $this->lead(2);
        $this->sent($opened, 6, ['openedAt' => Carbon::now()->subDays(5)]);
        $checked = $this->lead(3, ['verificationStatus' => OutreachLead::VERIFY_VERIFIED, 'verificationResult' => 'valid',
            'outreachStatus' => OutreachLead::OUTREACH_UNCONTACTED]);

        $this->collect();
        $this->assertNull($this->contactOf($delivered->email));
        $this->assertNull($this->contactOf($checked->email));
        $o = $this->contactOf($opened->email);
        $this->assertSame([], $o->tagIds());
        $this->assertSame([], $o->businessKeys()); // the main mailbox's company is switched off

        // the email check, switched on: an address that exists comes in without an email
        Crm::saveSettings(['collectChecked' => true]);
        $checked->forceFill(['updated_at' => Carbon::now()->addMinute()])->save();
        $this->collect();
        $this->assertSame('checked', $this->contactOf($checked->email)->emailStatus);

        // switched off altogether: nobody new
        Crm::saveSettings(['collect' => false]);
        $late = $this->lead(4);
        $this->sent($late, 1, ['openedAt' => Carbon::now()]);
        $this->collect();
        $this->assertNull($this->contactOf($late->email));
    }

    public function test_someone_the_inbox_only_wrote_to_is_not_a_lead_finder_lead(): void
    {
        $inboxOnly = $this->lead(1, ['emailSource' => OutreachLead::SOURCE_INBOX, 'placeId' => 'inbox:abc']);
        $this->reply($inboxOnly);

        $this->collect();

        $this->assertSame(0, CrmContact::count());
    }

    public function test_the_command_and_collect_now_run_it(): void
    {
        $lead = $this->lead(1);
        $this->sent($lead, 1, ['openedAt' => Carbon::now()]);

        $this->artisan('crm:collect')->assertExitCode(0);
        $this->assertNotNull($this->contactOf($lead->email));
        $this->assertSame(1, (int) Crm::state('lastRun')['added']);

        $two = $this->lead(2);
        $this->sent($two, 1, ['openedAt' => Carbon::now()]);
        $this->actingAs($this->admin())->postJson(route('crm.collect-now'))->assertOk()->assertJsonPath('success', true);
        $this->assertNotNull($this->contactOf($two->email));
    }

    public function test_the_contact_persons_name_is_read_from_the_ai_note(): void
    {
        $this->assertSame(['Ana', 'Cruz'], CrmCollector::personOf('Contact person: Ana Cruz | Facebook page'));
        $this->assertSame(['Ramon', null], CrmCollector::personOf("Contact person: Engr. Ramon (manager)\nother"));
        $this->assertSame([null, null], CrmCollector::personOf('Contact person: The Owner'));
        $this->assertSame([null, null], CrmCollector::personOf('No person named'));
    }
}
