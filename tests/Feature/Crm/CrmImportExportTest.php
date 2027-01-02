<?php

namespace Tests\Feature\Crm;

use App\Modules\Crm\Models\CrmContact;
use App\Modules\Crm\Models\CrmField;
use App\Modules\Crm\Models\CrmTag;
use Carbon\Carbon;
use Illuminate\Http\UploadedFile;

/**
 * CRM > Contacts > Import / Export (2027-01-02): a CSV file in, its columns matched to the
 * details, the companies and tags given, an address that is a contact already left, filled
 * or written over, then what Lead Finder knows brought in; and the contacts out as a CSV.
 */
class CrmImportExportTest extends CrmTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->actingAs($this->admin());
    }

    private function upload(string $csv, string $name = 'contacts.csv')
    {
        $path = tempnam(sys_get_temp_dir(), 'crmcsv');
        file_put_contents($path, $csv);

        return $this->post(route('crm.import.preview'), ['file' => new UploadedFile($path, $name, 'text/csv', null, true)], ['Accept' => 'application/json']);
    }

    public function test_a_csv_file_comes_in(): void
    {
        $rooms = CrmField::create(['fieldKey' => 'rooms', 'label' => 'Rooms', 'type' => 'number', 'fieldOrder' => 1, 'delete_status' => 'active']);
        $vip = $this->tag('VIP');
        $existing = $this->contact(['email' => 'ana@alpha.test', 'firstName' => 'Ana', 'phone' => '', 'businessName' => 'Alpha Inn']);
        // an address Lead Finder emailed and that opened: its status comes with it
        $lead = $this->lead(1, ['email' => 'ben@beta.test']);
        $this->sent($lead, 1, ['openedAt' => Carbon::now()]);

        // Excel's file: a BOM, a semicolon, Windows-1252 letters
        $csv = "\xEF\xBB\xBFE-mail;Full name;Company;Mobile;Rooms;Tags;Our company\r\n"
            . "ana@alpha.test;Ana Reyes;Alpha Inn Two;0917 000 1111;12;VIP;anee.io\r\n"
            . "BEN@beta.test;Ben Cruz;Beta Farm;;8;Farmers, Rice;TouristGuide.ph\r\n"
            . "ben@beta.test;Ben Again;Twice;;;;\r\n"
            . ";;Only a business;;;;\r\n"
            . "not-an-email;Bad Row;;;;;\r\n"
            . ";;;;;;\r\n";
        $r = $this->upload($csv)->assertOk()->assertJsonPath('success', true);
        $this->assertSame(['E-mail', 'Full name', 'Company', 'Mobile', 'Rooms', 'Tags', 'Our company'], $r->json('data.header'));
        $this->assertSame(['email', 'name', 'businessName', 'phone', 'fields.rooms', 'tags', 'companies'], $r->json('data.guess'));
        $this->assertSame(6, $r->json('data.total'));
        $token = $r->json('data.token');

        $in = $this->postJson(route('crm.import'), ['token' => $token, 'map' => json_encode($r->json('data.guess')), 'duplicates' => 'fill',
            'companies' => ['meetly'], 'tags' => [$vip->id]])->assertOk();
        $this->assertSame(2, $in->json('data.created'));
        $this->assertSame(1, $in->json('data.updated'));
        $this->assertSame(1, $in->json('data.skipped')); // Ben twice
        $this->assertSame(1, $in->json('data.failed'));
        $this->assertStringContainsString('Row 6', implode(' ', $in->json('data.problems')));

        // fill: what was empty is filled, what was there stays
        $a = $existing->fresh();
        $this->assertSame('Alpha Inn', $a->businessName);
        $this->assertSame('0917 000 1111', $a->phone);
        $this->assertSame('Ana', $a->firstName);
        $this->assertSame(['rooms' => '12'], $a->fields);
        $this->assertEqualsCanonicalizing(['anee', 'meetly'], $a->businessKeys());

        $b = CrmContact::where('email', 'ben@beta.test')->firstOrFail();
        $this->assertSame(['Ben', 'Cruz'], [$b->firstName, $b->lastName]);
        $this->assertSame(CrmContact::SOURCE_IMPORT, $b->source);
        // the file's and the import's companies, and John Tugare's: Lead Finder emailed him from the main mailbox
        $this->assertEqualsCanonicalizing(['touristguideph', 'meetly', 'johntugare'], $b->businessKeys());
        $tags = CrmTag::whereIn('id', $b->tagIds())->pluck('name')->sort()->values()->all();
        $this->assertSame(['Farmers', 'Rice', 'VIP'], $tags); // new tags made on the way
        $this->assertSame('opened', $b->emailStatus); // what Lead Finder knows came with it

        $this->assertTrue(CrmContact::where('businessName', 'Only a business')->whereNull('email')->exists());

        // the file is gone once imported
        $this->postJson(route('crm.import'), ['token' => $token, 'map' => json_encode(['email'])])->assertStatus(422);
    }

    public function test_overwrite_and_skip(): void
    {
        $existing = $this->contact(['email' => 'ana@alpha.test', 'firstName' => 'Ana', 'businessName' => 'Alpha Inn']);
        $csv = "email,business\nana@alpha.test,Alpha Resort\n";

        $t = $this->upload($csv)->json('data.token');
        $this->postJson(route('crm.import'), ['token' => $t, 'map' => ['email', 'businessName'], 'duplicates' => 'skip'])->assertOk()->assertJsonPath('data.skipped', 1);
        $this->assertSame('Alpha Inn', $existing->fresh()->businessName);

        $t = $this->upload($csv)->json('data.token');
        $this->postJson(route('crm.import'), ['token' => $t, 'map' => ['email', 'businessName'], 'duplicates' => 'overwrite'])->assertOk()->assertJsonPath('data.updated', 1);
        $this->assertSame('Alpha Resort', $existing->fresh()->businessName);
    }

    public function test_a_file_that_cannot_come_in(): void
    {
        $this->upload('just words', 'contacts.xlsx')->assertStatus(422);
        $this->upload('')->assertStatus(422)->assertJsonPath('message', 'The file has no rows.');
        $t = $this->upload("notes,more\nhello,there\n")->json('data.token');
        $this->postJson(route('crm.import'), ['token' => $t, 'map' => ['', '']])->assertStatus(422)->assertJsonPath('message', 'Match at least one column.');
        $this->postJson(route('crm.import'), ['token' => $t, 'map' => ['jobTitle', '']])->assertStatus(422)
            ->assertJsonPath('message', 'Match the email, a name, the business or the phone column.');
        $this->postJson(route('crm.import'), ['token' => '../../.env', 'map' => ['email']])->assertStatus(422);

        // another account's file cannot be taken by its name
        $other = $this->admin('other@example.test');
        $this->actingAs($other)->postJson(route('crm.import'), ['token' => $t, 'map' => ['email']])->assertStatus(422)
            ->assertJsonPath('message', 'The file is gone (an hour or more passed, or it was imported). Pick it again.');
    }

    public function test_the_contacts_go_out_as_a_csv(): void
    {
        CrmField::create(['fieldKey' => 'rooms', 'label' => 'Rooms', 'type' => 'number', 'fieldOrder' => 1, 'delete_status' => 'active']);
        $vip = $this->tag('VIP');
        $a = $this->contact(['email' => 'ana@alpha.test', 'firstName' => 'Ana', 'businessName' => '=HYPERLINK("http://evil.test")', 'fields' => ['rooms' => 12]], ['anee'], [$vip->id]);
        $b = $this->contact(['email' => 'ben@beta.test', 'firstName' => 'Ben'], ['touristguideph']);
        $this->suppress('ben@beta.test');

        $csv = $this->get(route('crm.export', ['f' => json_encode(['companies' => ['anee', 'touristguideph']])]))->assertOk()->streamedContent();
        $this->assertStringStartsWith("\xEF\xBB\xBF", $csv);
        $rows = array_map('str_getcsv', array_filter(explode("\n", str_replace("\r", '', substr($csv, 3)))));
        $head = array_flip($rows[0]);
        $this->assertArrayHasKey('Rooms', $head);
        $byEmail = [];
        foreach (array_slice($rows, 1) as $row) {
            $byEmail[$row[$head['Email']]] = $row;
        }
        $this->assertCount(2, $byEmail);
        $ana = $byEmail['ana@alpha.test'];
        $this->assertSame('\'=HYPERLINK("http://evil.test")', $ana[$head['Business']]); // never a formula in Excel
        $this->assertSame('12', $ana[$head['Rooms']]);
        $this->assertSame('VIP', $ana[$head['Tags']]);
        $this->assertSame('anee.io', $ana[$head['Our companies']]);
        $this->assertSame('No: on Lead Finder\'s do-not-email list', $byEmail['ben@beta.test'][$head['Can be emailed']]);
        $this->assertSame('Yes', $ana[$head['Can be emailed']]);

        // only the ticked ones
        $csv = $this->get(route('crm.export', ['ids' => [$b->id]]))->assertOk()->streamedContent();
        $this->assertStringContainsString('ben@beta.test', $csv);
        $this->assertStringNotContainsString('ana@alpha.test', $csv);
    }
}
