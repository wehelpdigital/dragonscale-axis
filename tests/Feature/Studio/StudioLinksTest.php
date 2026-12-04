<?php

namespace Tests\Feature\Studio;

use App\Models\StudioFbGroup;
use App\Models\StudioGroupShare;
use App\Models\StudioLinkClick;
use App\Models\StudioPost;
use App\Models\StudioPostTarget;
use App\Models\StudioProfileShare;
use App\Models\StudioSetting;
use App\Models\StudioShortLink;
use App\Services\Studio\StudioLinks;
use App\Services\Studio\StudioPublisher;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;

/**
 * Tracked links: every link in a post goes out as {base}/go?c={code}, with UTM
 * codes on company-website links; /go counts the click (bots kept apart) and
 * redirects; the Links settings; the Link clicks numbers on Studio > Results.
 */
class StudioLinksTest extends StudioTestCase
{
    private const IPHONE_FB = 'Mozilla/5.0 (iPhone; CPU iPhone OS 17_5 like Mac OS X) AppleWebKit/605.1.15 (KHTML, like Gecko) Mobile/15E148 [FBAN/FBIOS;FBAV/470.0.0.43.109;FBDV/iPhone15,2;FBMD/iPhone;FBSN/iOS;FBSV/17.5;FBLC/en_US;FBOP/80]';

    private const DESKTOP = 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/131.0.0.0 Safari/537.36';

    private const FB_CRAWLER = 'facebookexternalhit/1.1 (+http://www.facebook.com/externalhit_uatext.php)';

    /** A post of anee.io going to each platform; returns the targets keyed by platform. */
    private function targets(string $caption, array $platforms = ['facebook'], ?int $userId = null): array
    {
        $post = StudioPost::create([
            'usersId' => $userId ?? $this->admin()->id,
            'brandId' => $this->brand()->id,
            'mediaId' => $this->media('image', 600)->id,
            'caption' => $caption,
            'scheduledAt' => now('Asia/Manila')->subMinute(),
            'status' => 'scheduled',
            'delete_status' => 'active',
        ]);
        $out = [];
        foreach ($platforms as $platform) {
            $out[$platform] = StudioPostTarget::create([
                'postId' => $post->id,
                'accountId' => $this->account($platform, $platform === 'facebook' ? ['externalId' => '111', 'accessToken' => 'page-token', 'meta' => ['pageId' => '111']] : [])->id,
                'platform' => $platform,
                'status' => 'scheduled',
                'scheduledAt' => now('Asia/Manila')->subMinute(),
                'delete_status' => 'active',
            ]);
        }

        return $out;
    }

    private function codeIn(string $text): string
    {
        $this->assertSame(1, preg_match('~http://localhost/go\?c=([A-Za-z0-9]{7})~', $text, $m), 'no short link in: ' . $text);

        return $m[1];
    }

    private function link(string $code): StudioShortLink
    {
        return StudioShortLink::where('code', $code)->firstOrFail();
    }

    private function aLink(array $over = []): StudioShortLink
    {
        return StudioShortLink::create(array_merge([
            'code' => StudioLinks::newCode(),
            'usersId' => $this->admin()->id,
            'brandId' => $this->brand()->id,
            'channel' => 'facebook',
            'originalUrl' => 'https://anee.io/plant',
            'targetUrl' => 'https://anee.io/plant?utm_source=facebook&utm_medium=social',
            'delete_status' => 'active',
        ], $over));
    }

    // ------------------------------------------------------------------
    // trackCaption

    public function test_every_link_becomes_a_short_link_and_only_company_websites_get_utm_codes(): void
    {
        StudioSetting::put('links.base', null);
        $t = $this->targets("Plant now: https://anee.io/guide?crop=rice#steps. Shop: https://shop.anee.io/seeds, and https://www.anee.io/x\nNews: https://example.com/story.")['facebook'];
        $postId = $t->postId;

        $out = StudioLinks::trackCaption($t->writtenCaption(), $t);

        $this->assertSame(4, StudioShortLink::count());
        $this->assertStringNotContainsString('anee.io', $out);
        $this->assertStringNotContainsString('example.com', $out);
        $this->assertStringContainsString('#steps', StudioShortLink::where('originalUrl', 'https://anee.io/guide?crop=rice#steps')->value('targetUrl'));
        $this->assertMatchesRegularExpression('~^Plant now: http://localhost/go\?c=[A-Za-z0-9]{7}\. Shop: http://localhost/go\?c=[A-Za-z0-9]{7}, and http://localhost/go\?c=[A-Za-z0-9]{7}\nNews: http://localhost/go\?c=[A-Za-z0-9]{7}\.$~', $out);

        $guide = StudioShortLink::where('originalUrl', 'https://anee.io/guide?crop=rice#steps')->firstOrFail();
        $this->assertSame('https://anee.io/guide?crop=rice&utm_source=facebook&utm_medium=social&utm_campaign=studio-' . $postId . '&utm_content=aneeio#steps', $guide->targetUrl);
        $this->assertSame(['utm_source' => 'facebook', 'utm_medium' => 'social', 'utm_campaign' => 'studio-' . $postId, 'utm_content' => 'aneeio'], $guide->utm);
        $this->assertSame(['facebook', $t->id, $postId, $this->brand()->id, $this->admin()->id], [$guide->channel, (int) $guide->targetId, $guide->postId, $guide->brandId, (int) $guide->usersId]);

        // a subdomain and www. are the company's website too
        $this->assertStringContainsString('utm_source=facebook', StudioShortLink::where('originalUrl', 'https://shop.anee.io/seeds')->value('targetUrl'));
        $this->assertStringContainsString('utm_source=facebook', StudioShortLink::where('originalUrl', 'https://www.anee.io/x')->value('targetUrl'));

        // another site: shortened (counted) but no UTM codes
        $other = StudioShortLink::where('originalUrl', 'https://example.com/story')->firstOrFail();
        $this->assertSame('https://example.com/story', $other->targetUrl);
        $this->assertNull($other->utm);
    }

    public function test_existing_utm_codes_are_kept_and_short_links_are_not_shortened_again(): void
    {
        $t = $this->targets('x', ['instagram'])['instagram'];
        $own = $this->aLink(['code' => 'Ab3xY7q']);
        $caption = 'From the newsletter https://anee.io/a?utm_source=newsletter&utm_campaign=dec and again http://localhost/go?c=Ab3xY7q';

        $out = StudioLinks::trackCaption($caption, $t);

        $this->assertStringEndsWith(' and again http://localhost/go?c=Ab3xY7q', $out);
        $this->assertSame(2, StudioShortLink::count(), 'only the newsletter link is new');
        $link = StudioShortLink::where('originalUrl', 'https://anee.io/a?utm_source=newsletter&utm_campaign=dec')->firstOrFail();
        $this->assertSame('https://anee.io/a?utm_source=newsletter&utm_campaign=dec', $link->targetUrl);
        $this->assertSame('instagram', $link->channel);
        $this->assertNotSame($own->id, $link->id);

        // an older short address of ours (a code we made) is not shortened again either
        $this->assertSame('see https://go.old.example/go?c=Ab3xY7q', StudioLinks::trackCaption('see https://go.old.example/go?c=Ab3xY7q', $t));
    }

    public function test_one_link_per_address_per_target_reused_when_published_again(): void
    {
        $targets = $this->targets('Visit https://anee.io/plan now, yes https://anee.io/plan', ['facebook', 'x']);

        $fb = StudioLinks::trackCaption($targets['facebook']->writtenCaption(), $targets['facebook']);
        preg_match_all('~go\?c=([A-Za-z0-9]{7})~', $fb, $m);
        $this->assertCount(2, $m[1]);
        $this->assertSame($m[1][0], $m[1][1], 'the same address twice in one caption is one link');
        $this->assertSame(1, StudioShortLink::count());

        $x = StudioLinks::trackCaption($targets['x']->writtenCaption(), $targets['x']);
        $this->assertNotSame($m[1][0], $this->codeIn($x), 'each target has its own link');
        $this->assertSame(2, StudioShortLink::count());
        $this->assertStringContainsString('utm_source=x', $this->link($this->codeIn($x))->targetUrl);

        // published again: the same rows and codes
        $this->assertSame($fb, StudioLinks::trackCaption($targets['facebook']->writtenCaption(), $targets['facebook']));
        $this->assertSame(2, StudioShortLink::count());

        // UTM codes switched off since: the same link, now without them
        StudioSetting::put('links.utm', '0');
        $this->assertSame($fb, StudioLinks::trackCaption($targets['facebook']->writtenCaption(), $targets['facebook']));
        $this->assertSame('https://anee.io/plan', $this->link($m[1][0])->targetUrl);
    }

    public function test_the_short_address_setting_is_used_for_new_links(): void
    {
        StudioSetting::put('links.base', 'https://go.anee.io');
        $t = $this->targets('https://anee.io/x', ['linkedin'])['linkedin'];

        $out = StudioLinks::trackCaption($t->writtenCaption(), $t);

        $this->assertMatchesRegularExpression('~^https://go\.anee\.io/go\?c=[A-Za-z0-9]{7}$~', $out);
        $this->assertSame($out, StudioLinks::trackCaption($out, $t), 'already short');
    }

    public function test_codes_are_seven_letters_and_never_repeat(): void
    {
        $codes = [];
        for ($i = 0; $i < 300; $i++) {
            $code = StudioLinks::newCode();
            $this->assertMatchesRegularExpression('/^[0-9A-Za-z]{7}$/', $code);
            $codes[$code] = true;
            $this->aLink(['code' => $code]);
        }
        $this->assertCount(300, $codes);
    }

    public function test_group_and_profile_share_links(): void
    {
        $t = $this->targets('Our guide https://anee.io/guide')['facebook'];
        $group = StudioFbGroup::create(['usersId' => $this->admin()->id, 'brandId' => $this->brand()->id, 'name' => 'Rice Farmers PH', 'url' => 'https://www.facebook.com/groups/ricefarmersph/', 'fbGroupId' => 'ricefarmersph', 'delete_status' => 'active']);
        $share = StudioGroupShare::create(['usersId' => $this->admin()->id, 'brandId' => $this->brand()->id, 'groupId' => $group->id, 'postId' => $t->postId, 'targetId' => $t->id, 'postUrl' => 'https://www.facebook.com/111_999', 'status' => 'writing', 'delete_status' => 'active']);

        $this->assertSame('https://anee.io/guide', StudioLinks::destination($t->writtenCaption(), $this->brand()));
        $this->assertSame('https://anee.io', StudioLinks::destination('no link here', $this->brand()));

        $link = StudioLinks::forGroupShare($share, 'https://anee.io/guide');
        $this->assertSame(['group', $share->id, $t->postId], [$link->channel, (int) $link->groupShareId, $link->postId]);
        $this->assertSame('https://anee.io/guide?utm_source=facebook&utm_medium=group&utm_campaign=studio-' . $t->postId . '&utm_content=ricefarmersph', $link->targetUrl);
        $this->assertSame($link->id, StudioLinks::forGroupShare($share, 'https://anee.io/guide')->id, 'the same share and address: the same link');
        $this->assertSame('http://localhost/go?c=' . $link->code, StudioLinks::shortUrl($link));

        // the Page post's own link for the same address is a separate one
        $page = StudioLinks::trackCaption($t->writtenCaption(), $t);
        $this->assertNotSame($link->code, $this->codeIn($page));

        $profile = StudioProfileShare::create(['usersId' => $this->admin()->id, 'postId' => $t->postId, 'targetId' => $t->id, 'brandId' => $this->brand()->id, 'postUrl' => 'https://www.facebook.com/111_999', 'status' => 'writing', 'delete_status' => 'active']);
        $p = StudioLinks::forProfileShare($profile, 'https://anee.io/guide');
        $this->assertSame(['profile', $profile->id], [$p->channel, (int) $p->profileShareId]);
        $this->assertStringContainsString('utm_medium=profile', $p->targetUrl);
        $this->assertStringContainsString('utm_content=aneeio', $p->targetUrl);

        $this->expectException(\RuntimeException::class);
        StudioLinks::forGroupShare($share, 'not a link');
    }

    // ------------------------------------------------------------------
    // Publishing

    public function test_the_caption_sent_to_the_platform_carries_the_short_link(): void
    {
        $t = $this->targets("Rice planting guide: https://anee.io/guide\n#anee")['facebook'];
        Http::fake(['graph.facebook.com/v27.0/111/photos' => Http::response(['id' => 'ph-1', 'post_id' => '111_999'])]);

        $this->assertSame(1, StudioPublisher::publishDue());

        $t = $t->fresh();
        $this->assertSame('published', $t->status);
        $code = $this->codeIn((string) $t->publishedCaption);
        $this->assertSame("Rice planting guide: http://localhost/go?c={$code}\n#anee", $t->publishedCaption);
        $this->assertSame($t->publishedCaption, $t->captionText());
        $this->assertSame("Rice planting guide: https://anee.io/guide\n#anee", $t->writtenCaption());
        Http::assertSent(fn (Request $r) => $r['caption'] === "Rice planting guide: http://localhost/go?c={$code}\n#anee");
        $this->assertSame(['facebook', $t->id], [$this->link($code)->channel, (int) $this->link($code)->targetId]);
    }

    public function test_switched_off_the_caption_goes_out_as_written(): void
    {
        StudioSetting::put('links.enabled', '0');
        $t = $this->targets('Guide: https://anee.io/guide')['facebook'];
        Http::fake(['graph.facebook.com/v27.0/111/photos' => Http::response(['id' => 'ph-1', 'post_id' => '111_999'])]);

        StudioPublisher::publishDue();

        $this->assertNull($t->fresh()->publishedCaption);
        $this->assertSame(0, StudioShortLink::count());
        Http::assertSent(fn (Request $r) => $r['caption'] === 'Guide: https://anee.io/guide');
    }

    public function test_a_short_link_that_would_pass_the_limit_is_not_used(): void
    {
        // Facebook takes 5000 characters: the written caption fits, the tracked one would not
        $caption = str_repeat('a', 4980) . ' https://x.io/a';
        $t = $this->targets($caption)['facebook'];
        Http::fake(['graph.facebook.com/v27.0/111/photos' => Http::response(['id' => 'ph-1', 'post_id' => '111_999'])]);

        StudioPublisher::publishDue();

        $t = $t->fresh();
        $this->assertSame('published', $t->status);
        $this->assertNull($t->publishedCaption);
        Http::assertSent(fn (Request $r) => $r['caption'] === $caption);
    }

    public function test_a_retry_after_an_edit_sends_the_new_words(): void
    {
        $t = $this->targets('Old https://anee.io/old')['facebook'];
        Http::fake(['graph.facebook.com/v27.0/111/photos' => Http::sequence()
            ->push(['error' => ['message' => '(#100) Invalid parameter', 'code' => 100]], 400)
            ->push(['id' => 'ph-1', 'post_id' => '111_999'])]);

        StudioPublisher::publishDue();
        $this->assertSame('failed', $t->fresh()->status);
        $this->assertStringContainsString('/go?c=', (string) $t->fresh()->publishedCaption);

        $t->fresh()->forceFill(['caption' => 'New words, no link'])->save();
        StudioPublisher::retry($t->fresh());
        StudioPublisher::publishDue();

        $t = $t->fresh();
        $this->assertSame('published', $t->status);
        $this->assertNull($t->publishedCaption);
        $this->assertSame('New words, no link', $t->captionText());
    }

    // ------------------------------------------------------------------
    // /go

    public function test_a_click_is_counted_and_redirected_without_a_session(): void
    {
        $link = $this->aLink();

        $res = $this->withHeaders(['User-Agent' => self::IPHONE_FB, 'CF-IPCountry' => 'ph', 'Referer' => 'https://l.facebook.com/l.php?u=x', 'CF-Connecting-IP' => '203.0.113.5'])
            ->get('/go?c=' . $link->code);

        $res->assertStatus(302)->assertRedirect('https://anee.io/plant?utm_source=facebook&utm_medium=social');
        $res->assertHeader('X-Studio-Links', '1');
        $this->assertStringContainsString('no-store', (string) $res->headers->get('Cache-Control'));
        $this->assertSame([], $res->headers->getCookies(), 'no session cookie, no XSRF cookie');
        $route = app('router')->getRoutes()->match(\Illuminate\Http\Request::create('/go?c=x'));
        $this->assertSame('studio-link.go', $route->getName());
        $middleware = app('router')->gatherRouteMiddleware($route);
        foreach ([\Illuminate\Session\Middleware\StartSession::class, \App\Http\Middleware\VerifyCsrfToken::class, \App\Http\Middleware\EncryptCookies::class, \App\Http\Middleware\SingleSession::class] as $session) {
            $this->assertNotContains($session, $middleware);
        }

        $link->refresh();
        $this->assertSame([1, 1], [$link->clicks, $link->uniqueClicks]);
        $this->assertNotNull($link->lastClickAt);
        $click = StudioLinkClick::firstOrFail();
        $this->assertSame(['PH', 'mobile', 'iOS', 'Facebook app', 'l.facebook.com', false, true],
            [$click->country, $click->device, $click->os, $click->browser, $click->referrerHost, $click->isBot, $click->isUnique]);
        $this->assertSame(hash('sha256', '203.0.113.5' . config('app.key')), $click->ipHash);
    }

    public function test_facebooks_preview_crawler_is_redirected_but_not_counted(): void
    {
        $link = $this->aLink();

        foreach ([self::FB_CRAWLER, 'WhatsApp/2.24.1.6 A', 'curl/8.4.0', 'Mozilla/5.0 (X11; Linux x86_64) AppleWebKit/537.36 (KHTML, like Gecko) HeadlessChrome/120.0.0.0 Safari/537.36', ''] as $ua) {
            $this->withHeaders(['User-Agent' => $ua])->get('/go?c=' . $link->code)->assertRedirect($link->targetUrl);
        }
        // a browser's prefetch is not a click either
        $this->withHeaders(['User-Agent' => self::DESKTOP, 'Sec-Purpose' => 'prefetch'])->get('/go?c=' . $link->code)->assertRedirect($link->targetUrl);

        $link->refresh();
        $this->assertSame([0, 0, null], [$link->clicks, $link->uniqueClicks, $link->lastClickAt]);
        $this->assertSame(6, StudioLinkClick::where('isBot', true)->count());
        $this->assertSame(0, StudioLinkClick::where('isUnique', true)->count());
    }

    public function test_the_same_person_counts_once_a_day(): void
    {
        $link = $this->aLink();
        $as = fn (string $ip, string $ua) => $this->withHeaders(['User-Agent' => $ua, 'CF-Connecting-IP' => $ip])->get('/go?c=' . $link->code)->assertStatus(302);

        $as('198.51.100.7', self::IPHONE_FB);
        $as('198.51.100.7', self::IPHONE_FB);
        $this->assertSame([2, 1], [$link->fresh()->clicks, $link->fresh()->uniqueClicks]);

        $as('198.51.100.7', self::DESKTOP);   // another device on the same network
        $as('198.51.100.8', self::IPHONE_FB); // another person
        $this->assertSame([4, 3], [$link->fresh()->clicks, $link->fresh()->uniqueClicks]);

        $this->travel(25)->hours();
        $as('198.51.100.7', self::IPHONE_FB);
        $this->assertSame([5, 4], [$link->fresh()->clicks, $link->fresh()->uniqueClicks]);
        $this->assertSame(5, StudioLinkClick::count());
    }

    public function test_an_unknown_code_gets_a_small_not_found_page(): void
    {
        $this->aLink(['code' => 'Known12']);
        $this->aLink(['code' => 'Gone123', 'delete_status' => 'deleted']);

        foreach (['/go?c=Nope123', '/go?c=Gone123', '/go?c=', '/go', '/go?c=../etc', '/go?c[]=x'] as $url) {
            $this->get($url)->assertNotFound()->assertSee('This link is not available')->assertHeader('X-Studio-Links', '1');
        }
        $this->assertSame(0, StudioLinkClick::count());
    }

    public function test_a_broken_click_log_never_breaks_the_redirect(): void
    {
        $link = $this->aLink();
        Schema::drop('studio_link_clicks');

        $this->withHeaders(['User-Agent' => self::DESKTOP])->get('/go?c=' . $link->code)->assertRedirect($link->targetUrl);
        $this->assertSame(0, $link->fresh()->clicks);
    }

    public function test_user_agents_are_read_sensibly(): void
    {
        $this->assertSame(['bot' => false, 'device' => 'mobile', 'os' => 'Android', 'browser' => 'Chrome'],
            StudioLinks::client('Mozilla/5.0 (Linux; Android 14; SM-A546E) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/131.0.0.0 Mobile Safari/537.36'));
        $this->assertSame(['bot' => false, 'device' => 'tablet', 'os' => 'iOS', 'browser' => 'Safari'],
            StudioLinks::client('Mozilla/5.0 (iPad; CPU OS 17_5 like Mac OS X) AppleWebKit/605.1.15 (KHTML, like Gecko) Version/17.5 Mobile/15E148 Safari/604.1'));
        $this->assertSame(['bot' => false, 'device' => 'desktop', 'os' => 'Windows', 'browser' => 'Chrome'], StudioLinks::client(self::DESKTOP));
        $this->assertSame('Instagram app', StudioLinks::client('Mozilla/5.0 (iPhone; CPU iPhone OS 17_4 like Mac OS X) AppleWebKit/605.1.15 (KHTML, like Gecko) Mobile/15E148 Instagram 312.0.0.32.112 (iPhone14,5; iOS 17_4; en_US)')['browser']);
        $this->assertFalse(StudioLinks::client('Mozilla/5.0 (Linux; Android 13; CUBOT X30) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/120.0 Mobile Safari/537.36')['bot']);
        foreach ([self::FB_CRAWLER, 'Facebot', 'Twitterbot/1.0', 'LinkedInBot/1.0 (compatible; Mozilla/5.0)', 'Slackbot-LinkExpanding 1.0 (+https://api.slack.com/robots)',
            'TelegramBot (like TwitterBot)', 'Mozilla/5.0 (compatible; Discordbot/2.0; +https://discordapp.com)', 'Mozilla/5.0 (compatible; Googlebot/2.1; +http://www.google.com/bot.html)',
            'Mozilla/5.0 (compatible; bingbot/2.0; +http://www.bing.com/bingbot.htm)', 'python-requests/2.31.0', 'meta-externalagent/1.1'] as $ua) {
            $this->assertTrue(StudioLinks::client($ua)['bot'], $ua);
        }
    }

    // ------------------------------------------------------------------
    // Settings

    public function test_link_settings_save(): void
    {
        $this->postJson(route('studio-links.settings'), ['enabled' => 0])->assertStatus(401);
        $this->assertTrue(StudioLinks::enabled());
        $this->assertTrue(StudioLinks::utmOn());
        $this->assertSame('http://localhost', StudioLinks::base());

        $this->actingAs($this->admin())->get(route('studio-settings.index'))->assertOk()->assertSee('Tracked links')->assertSee('stLinksForm', false);

        $this->actingAs($this->admin())->postJson(route('studio-links.settings'), ['enabled' => 0, 'utm' => 1, 'base' => ''])
            ->assertOk()->assertJsonPath('data.enabled', false)->assertJsonPath('data.base', 'http://localhost');
        $this->assertFalse(StudioLinks::enabled());
        $this->assertTrue(StudioLinks::utmOn());

        // a short address must answer from this app first: a parked domain, then DS AXIS's own not-found page
        Http::fake(['go.anee.io/*' => Http::sequence()
            ->push('<html>parked</html>', 200)
            ->push('not found', 404, ['X-Studio-Links' => '1'])]);
        $this->actingAs($this->admin())->postJson(route('studio-links.settings'), ['enabled' => 1, 'utm' => 1, 'base' => 'https://go.anee.io'])
            ->assertStatus(422)->assertJsonPath('success', false);
        $this->assertSame('http://localhost', StudioLinks::base());
        $this->assertFalse(StudioLinks::enabled(), 'nothing saved');

        $this->actingAs($this->admin())->postJson(route('studio-links.settings'), ['enabled' => 1, 'utm' => 0, 'base' => 'https://GO.anee.io/'])
            ->assertOk()->assertJsonPath('data.base', 'https://go.anee.io');
        Http::assertSent(fn (Request $r) => str_starts_with($r->url(), 'https://go.anee.io/go?c='));
        $this->assertSame(['https://go.anee.io', true, false], [StudioLinks::base(), StudioLinks::enabled(), StudioLinks::utmOn()]);
        $this->assertSame('https://go.anee.io/go?c=Ab3xY7q', StudioLinks::shortUrl(new StudioShortLink(['code' => 'Ab3xY7q'])));

        $this->actingAs($this->admin())->postJson(route('studio-links.settings'), ['enabled' => 1, 'utm' => 1, 'base' => 'https://go.anee.io/links'])->assertStatus(422);
        $this->actingAs($this->admin())->postJson(route('studio-links.settings'), ['enabled' => 1, 'utm' => 1, 'base' => 'ftp://go.anee.io'])->assertStatus(422);
        $this->actingAs($this->admin())->postJson(route('studio-links.settings'), ['enabled' => 1, 'utm' => 1, 'base' => 'http://169.254.169.254'])->assertStatus(422);
        $this->actingAs($this->admin())->postJson(route('studio-links.settings'), ['enabled' => 1, 'utm' => 1, 'base' => 'http://localhost:8000'])->assertStatus(422);
        Http::assertSentCount(2); // only the two go.anee.io checks reached out
    }

    // ------------------------------------------------------------------
    // Results

    public function test_link_clicks_on_results_are_the_admins_own(): void
    {
        $this->getJson(route('studio-links.data'))->assertStatus(401);
        $me = $this->admin();
        $other = $this->admin('other@example.test');
        $mine = $this->targets('Mine https://anee.io/a', ['facebook', 'instagram']);
        $theirs = $this->targets('Theirs https://anee.io/b', ['x'], $other->id);
        $fbCode = $this->codeIn(StudioLinks::trackCaption($mine['facebook']->writtenCaption(), $mine['facebook']));
        $igCode = $this->codeIn(StudioLinks::trackCaption($mine['instagram']->writtenCaption(), $mine['instagram']));
        $xCode = $this->codeIn(StudioLinks::trackCaption($theirs['x']->writtenCaption(), $theirs['x']));
        $group = StudioFbGroup::create(['usersId' => $me->id, 'brandId' => $this->brand()->id, 'name' => 'Rice Farmers PH', 'url' => 'https://www.facebook.com/groups/ricefarmersph/', 'fbGroupId' => 'ricefarmersph', 'delete_status' => 'active']);
        $share = StudioGroupShare::create(['usersId' => $me->id, 'brandId' => $this->brand()->id, 'groupId' => $group->id, 'postId' => $mine['facebook']->postId, 'postUrl' => 'https://www.facebook.com/111_999', 'status' => 'published', 'delete_status' => 'active']);
        $groupCode = StudioLinks::forGroupShare($share, 'https://anee.io/a')->code;

        $click = fn (string $code, string $ip, string $ua = self::IPHONE_FB) => $this->withHeaders(['User-Agent' => $ua, 'CF-Connecting-IP' => $ip, 'CF-IPCountry' => 'PH'])->get('/go?c=' . $code)->assertStatus(302);
        $click($fbCode, '10.0.0.1');
        $click($fbCode, '10.0.0.1');
        $click($fbCode, '10.0.0.2', self::DESKTOP);
        $click($igCode, '10.0.0.3');
        $click($groupCode, '10.0.0.4');
        $click($groupCode, '10.0.0.5');
        $click($fbCode, '10.0.0.6', self::FB_CRAWLER);
        $click($xCode, '10.0.0.7');

        $d = $this->actingAs($me)->getJson(route('studio-links.data', ['days' => 7]))->assertOk()->assertJsonPath('success', true)->json('data');
        $this->assertSame(['clicks' => 6, 'unique' => 5, 'bots' => 1, 'links' => 3, 'posts' => 1], $d['totals']);
        $this->assertSame(['facebook' => 3, 'group' => 2, 'instagram' => 1], array_column($d['byChannel'], 'clicks', 'key'));
        $this->assertSame(['mobile' => 5, 'desktop' => 1], array_column($d['byDevice'], 'clicks', 'key'));
        $this->assertSame([['key' => 'PH', 'clicks' => 6]], $d['byCountry']);
        $this->assertCount(8, $d['byDay']);
        $this->assertSame(['clicks' => 6, 'unique' => 5], array_intersect_key(end($d['byDay']), ['clicks' => 1, 'unique' => 1]));
        $this->assertSame([$mine['facebook']->postId, 6, 5], [$d['topPosts'][0]['postId'], $d['topPosts'][0]['clicks'], $d['topPosts'][0]['unique']]);
        $this->assertSame(['facebook', 'group', 'instagram'], array_column($d['topPosts'][0]['channels'], 'key'));
        $this->assertSame([['groupId' => $group->id, 'name' => 'Rice Farmers PH', 'url' => 'https://www.facebook.com/groups/ricefarmersph/', 'brandId' => $this->brand()->id, 'clicks' => 2, 'unique' => 2, 'shares' => 1]], $d['topGroups']);
        $this->assertCount(6, $d['recent']);
        $this->assertStringNotContainsString('Theirs', json_encode($d));

        // a company and a channel
        $this->actingAs($me)->getJson(route('studio-links.data', ['days' => 7, 'channel' => 'group']))->assertJsonPath('data.totals.clicks', 2);
        $this->actingAs($me)->getJson(route('studio-links.data', ['days' => 7, 'brand' => $this->brand('johntugare')->id]))->assertJsonPath('data.totals.clicks', 0);

        // the other admin sees only theirs
        $this->actingAs($other)->getJson(route('studio-links.data', ['days' => 30]))->assertOk()->assertJsonPath('data.totals.clicks', 1)->assertJsonPath('data.topPosts.0.postId', $theirs['x']->postId);

        $this->actingAs($me)->get(route('studio-analytics.index'))->assertOk()->assertSee('Link clicks')->assertSee(route('studio-links.data'));
    }
}
