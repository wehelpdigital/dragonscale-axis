<?php

namespace Tests\Feature\SeoManager;

use App\Modules\SeoManager\Models\SeoIssue;
use App\Modules\SeoManager\Models\SeoSite;
use App\Modules\SeoManager\Services\AutoApprove;
use App\Modules\SeoManager\Services\Fixers\Fixer;
use App\Modules\SeoManager\Services\Fixers\WordPressFixer;
use App\Modules\VetDentistry\Models\VdWpSite;
use App\Modules\VetDentistry\Services\WordPress\WpClient;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;

/**
 * (2027-01-02) A WordPress website with the DS AXIS SEO Connector plugin: SEO Manager reads and
 * writes its pages' SEO title and description through the plugin, only after a person's Approve.
 */
class WordPressFixerTest extends SeoTestCase
{
    private const WP = 'https://vetdentistry.example.test';

    protected function setUp(): void
    {
        parent::setUp();
        (require base_path('app/Modules/VetDentistry/Database/Migrations/2027_01_02_110000_create_vd_wp_sites.php'))->up();
        AutoApprove::forget();
        Cache::flush();
    }

    private function wpSite(string $status = 'connected', string $role = 'main'): VdWpSite
    {
        $wp = VdWpSite::make($role, 'Vet Dentistry website', self::WP . '/');
        $wp->forceFill(['status' => $status])->save();

        return $wp->fresh();
    }

    private function seoSite(): SeoSite
    {
        return $this->site('vetdentistry', self::WP);
    }

    public function test_a_connected_wordpress_site_gets_its_fixer_and_others_do_not(): void
    {
        $site = $this->seoSite();
        $this->assertNull(Fixer::for($site), 'no WordPress site connected yet');

        $this->wpSite('new');
        $this->assertNull(Fixer::for($site), 'made but not connected');
        $this->wpSite('connected', 'course');
        $this->assertNull(Fixer::for($site), 'the course site is not the SEO site');

        $wp = $this->wpSite();
        $fixer = Fixer::for($site);
        $this->assertInstanceOf(WordPressFixer::class, $fixer);
        $this->assertSame('wordpress.' . $wp->id, $fixer->key());
        $this->assertInstanceOf(WordPressFixer::class, Fixer::byKey('wordpress.' . $wp->id));
        $this->assertNull(Fixer::byKey('wordpress.999'));

        // www. and a trailing slash are the same site; another host is not
        $this->assertInstanceOf(WordPressFixer::class, Fixer::for($this->site('vetdentistry', 'https://www.vetdentistry.example.test/')));
        $this->assertNull(Fixer::for($this->site('vetdentistry', 'https://another.example.test')));
        // TouristGuide.ph and anee.io keep their own fixers
        $this->assertNotInstanceOf(WordPressFixer::class, Fixer::for($this->site('anee', 'https://anee.example.test')));
    }

    public function test_locate_read_and_write_go_through_the_plugin(): void
    {
        $wp = $this->wpSite();
        $sent = [];
        $page = ['id' => 42, 'type' => 'post', 'url' => self::WP . '/dental-charting', 'title' => 'Dental charting', 'seo_title' => 'Old title', 'seo_description' => 'Old description'];
        Http::fake([
            self::WP . '/wp-json/dsaxis/v1/content_get' => function (Request $r) use ($wp, $page, &$sent) {
                $sent[] = ['content_get', $r->data()];

                return WpClient::fakeReply($wp, $page)($r);
            },
            self::WP . '/wp-json/dsaxis/v1/content_update' => function (Request $r) use ($wp, &$sent) {
                $sent[] = ['content_update', $r->data()];

                return WpClient::fakeReply($wp, ['id' => 42, 'changed' => ['seo_title']])($r);
            },
        ]);

        $fixer = Fixer::for($this->seoSite());
        $this->assertNull($fixer->locate('https://another.example.test/dental-charting', 'title'), 'another host');
        $this->assertNull($fixer->locate(self::WP . '/dental-charting', 'h1'), 'only the title and the description');
        $this->assertSame([], $sent, 'nothing asked for those');

        $target = $fixer->locate(self::WP . '/dental-charting', 'title');
        $this->assertSame(['fixer' => 'wordpress.' . $wp->id, 'table' => 'wordpress', 'id' => 42, 'column' => 'seo_title'], array_intersect_key($target, array_flip(['fixer', 'table', 'id', 'column'])));
        $this->assertStringContainsString('Post #42', $target['label']);
        $this->assertSame(['content_get', ['url' => self::WP . '/dental-charting']], $sent[0]);

        $this->assertSame('Old title', $fixer->read($target));
        $this->assertCount(1, $sent, 'the page read by its address is kept: read by id without asking again');

        $fixer->write($target, '  Dental charting for vets: a step-by-step guide  ', 'Mira');
        [$action, $body] = end($sent);
        $this->assertSame('content_update', $action);
        $this->assertSame(42, $body['id']);
        $this->assertSame(['seo_title' => 'Dental charting for vets: a step-by-step guide'], $body['changes']);
        $this->assertStringContainsString('Mira', $body['note']);

        // after a write the page is read again, not from the cache
        $before = count($sent);
        $fixer->read($target);
        $this->assertSame($before + 1, count($sent));
        $this->assertSame(['content_get', ['id' => 42]], end($sent));

        $desc = $fixer->locate(self::WP . '/dental-charting', 'description');
        $this->assertSame('seo_description', $desc['column']);
        $fixer->write($desc, str_repeat('x', 400), 'Mira');
        $this->assertSame(320, mb_strlen(end($sent)[1]['changes']['seo_description']), 'cut to what the field takes');
    }

    public function test_a_page_the_plugin_does_not_have_or_a_refusal(): void
    {
        $wp = $this->wpSite();
        $refuse = false;
        Http::fake([
            self::WP . '/wp-json/dsaxis/v1/content_get' => WpClient::fakeReply($wp, [], false, 404, ['code' => 'not_found', 'message' => 'No such page.']),
            self::WP . '/wp-json/dsaxis/v1/content_update' => function (Request $r) use ($wp, &$refuse) {
                $refuse = true;

                return WpClient::fakeReply($wp, [], false, 403, ['code' => 'not_allowed', 'message' => 'This site does not allow changes.'])($r);
            },
        ]);
        $fixer = Fixer::for($this->seoSite());
        $this->assertNull($fixer->locate(self::WP . '/no-such-page', 'title'));

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('WordPress did not take the change');
        try {
            $fixer->write(['fixer' => $fixer->key(), 'table' => 'wordpress', 'id' => 7, 'column' => 'seo_title', 'url' => self::WP . '/x'], 'A title', 'Mira');
        } finally {
            $this->assertTrue($refuse);
        }
    }

    public function test_autopilot_leaves_it_to_a_person_whose_approve_changes_the_page_and_undo_puts_it_back(): void
    {
        $wp = $this->wpSite();
        $site = $this->seoSite();
        $this->assertTrue((bool) \App\Modules\SeoManager\Models\SeoSetting::for($site->usersId)->autoApprove, 'autopilot is on');
        $old = 'An old title that Google cuts off because it is far too long to show';
        $new = 'Dental charting for vets, step by step';
        $issue = SeoIssue::create([
            'usersId' => $site->usersId, 'siteId' => $site->id, 'fingerprint' => 'wp1', 'code' => 'title_long', 'category' => 'content', 'severity' => 'medium',
            'title' => 'Title too long', 'detail' => 'Google cuts it.', 'url' => self::WP . '/dental-charting', 'status' => SeoIssue::OPEN,
            'fixType' => 'auto', 'fixer' => 'wordpress.' . $wp->id, 'fixField' => 'title', 'currentValue' => $old,
            'proposedValue' => $new, 'proposedBy' => 'ai', 'delete_status' => 'active',
        ]);
        $this->assertNull(AutoApprove::why($issue), 'on a site DS AXIS keeps itself this one would go by itself');

        $this->assertSame(0, AutoApprove::work());
        $this->assertSame(SeoIssue::OPEN, $issue->fresh()->status, 'waits for Approve');
        Http::assertNothingSent();

        // the WordPress page, as the plugin keeps it
        $page = ['id' => 42, 'type' => 'page', 'url' => self::WP . '/dental-charting', 'seo_title' => $old, 'seo_description' => ''];
        $updates = 0;
        Http::fake([
            self::WP . '/wp-json/dsaxis/v1/content_get' => function (Request $r) use ($wp, &$page) {
                return WpClient::fakeReply($wp, $page)($r);
            },
            self::WP . '/wp-json/dsaxis/v1/content_update' => function (Request $r) use ($wp, &$page, &$updates) {
                $updates++;
                $page = array_merge($page, (array) $r->data()['changes']);

                return WpClient::fakeReply($wp, ['id' => 42])($r);
            },
        ]);

        $r = \App\Modules\SeoManager\Services\Fixes::approve($issue->fresh(), null, $site->usersId, 'Mira');
        $this->assertTrue($r['applied']);
        $this->assertSame([1, $new, SeoIssue::APPLIED], [$updates, $page['seo_title'], $issue->fresh()->status]);
        $log = \App\Modules\SeoManager\Models\SeoFixLog::where('issueId', $issue->id)->firstOrFail();
        $this->assertSame(['wordpress.' . $wp->id, $old, $new, 'Mira'], [$log->fixer, $log->before, $log->after, $log->appliedBy]);

        Cache::flush();
        \App\Modules\SeoManager\Services\Fixes::undo($log, $site->usersId);
        $this->assertSame([2, $old], [$updates, $page['seo_title']], 'the old title is written back');
        $this->assertNotNull($log->fresh()->undoneAt);
        $this->assertSame(SeoIssue::OPEN, $issue->fresh()->status);
    }
}
