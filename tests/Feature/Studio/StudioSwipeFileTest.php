<?php

namespace Tests\Feature\Studio;

use App\Models\StudioSwipe;
use App\Models\StudioSwipeCategory;
use App\Models\StudioSwipeSetting;
use App\Services\Studio\StudioSwipeExtension;
use App\Services\Studio\StudioSwipes;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use ZipArchive;

/**
 * 2026-12-16, the user: "create an extension feature that i can download that
 * will allow me to have additional button on posts in the different social
 * media i am looking at that when clicked saves it as a bookmark in the system
 * and have the option to categorize it? so that i can easily save like a swipe
 * file". Studio > Swipe file, the "DS AXIS Swipe File" extension and its API.
 */
class StudioSwipeFileTest extends StudioTestCase
{
    private string $key = '';

    private function paired(): StudioSwipeSetting
    {
        $s = StudioSwipeSetting::for($this->admin()->id);
        $this->key = $s->issueAgentToken();

        return $s;
    }

    private function agent(string $method, string $path, array $body = [], array $files = [])
    {
        $headers = ['Authorization' => 'Bearer ' . $this->key, 'X-Agent-Version' => '1.0.0', 'Accept' => 'application/json'];
        if ($files) {
            return $this->withHeaders($headers)->call($method, '/api/studio-swipe/v1' . $path, $body, [], $files, $this->transformHeadersToServerVars($headers));
        }

        return $this->withHeaders($headers)->json($method, '/api/studio-swipe/v1' . $path, $body);
    }

    private function shot(int $w = 600, int $h = 400): UploadedFile
    {
        return UploadedFile::fake()->image('post.jpg', $w, $h);
    }

    public function test_the_extension_needs_its_own_key_and_says_who_it_is(): void
    {
        $this->getJson('/api/studio-swipe/v1/ping')->assertStatus(401)->assertJsonPath('error.code', 'unauthorized');
        $this->withHeaders(['Authorization' => 'Bearer fbs_' . str_repeat('a', 40)])->getJson('/api/studio-swipe/v1/ping')->assertStatus(401);

        $s = $this->paired();
        $this->assertStringStartsWith('sws_', $this->key);
        $this->assertSame(hash('sha256', $this->key), $s->fresh()->agentTokenHash);
        StudioSwipeCategory::create(['usersId' => $this->admin()->id, 'name' => 'Hooks', 'color' => '#2563eb', 'delete_status' => 'active']);

        $this->agent('GET', '/ping')->assertOk()
            ->assertJsonPath('data.account', 'Test Admin')
            ->assertJsonPath('data.categories.0.name', 'Hooks')
            ->assertJsonPath('data.count', 0);
        $s->refresh();
        $this->assertSame('1.0.0', $s->agentVersion);
        $this->assertNotNull($s->agentSeenAt);

        // a new key: the old one stops
        $old = $this->key;
        $this->actingAs($this->admin())->postJson(route('studio-swipes.token'))->assertOk()->assertJsonPath('success', true);
        $this->key = $old;
        $this->agent('GET', '/ping')->assertStatus(401);
    }

    public function test_a_post_is_saved_with_its_picture_once_and_saving_it_again_updates_it(): void
    {
        $this->paired();
        $uid = $this->admin()->id;
        $hooks = StudioSwipeCategory::create(['usersId' => $uid, 'name' => 'Hooks', 'color' => '#2563eb', 'delete_status' => 'active']);

        $res = $this->agent('POST', '/save', [
            'platform' => 'facebook',
            'url' => 'https://web.facebook.com/anee.io/posts/pfbid0abc123?__cft__[0]=AZX&__tn__=%2CO%2CP-R#top',
            'pageUrl' => 'https://www.facebook.com/?sk=h_chr',
            'authorName' => 'anee.io',
            'authorUrl' => 'https://www.facebook.com/anee.io?__tn__=-UC',
            'text' => "Stop guessing when to water.\n\n\n\nHere is how.",
            'mediaType' => 'image',
            'mediaUrl' => 'https://scontent.fmnl4-1.fna.fbcdn.net/v/t39/1.jpg?stp=1',
            'stats' => json_encode(['comments' => '12', 'shares' => '3', 'bogus' => '9', 'views' => 'none']),
            'categoryId' => $hooks->id,
            'note' => 'Great hook',
            'savedFrom' => 'button',
        ], ['shot' => $this->shot()]);
        $res->assertOk()->assertJsonPath('data.updated', false)->assertJsonPath('data.category.name', 'Hooks')
            ->assertJsonPath('data.url', 'https://www.facebook.com/anee.io/posts/pfbid0abc123');

        $swipe = StudioSwipe::firstOrFail();
        $this->assertSame('facebook', $swipe->platform);
        $this->assertSame('https://www.facebook.com/anee.io', $swipe->authorUrl);
        $this->assertSame("Stop guessing when to water.\n\nHere is how.", $swipe->text);
        $this->assertSame(['comments' => '12', 'shares' => '3'], $swipe->stats);
        $this->assertSame('Great hook', $swipe->note);
        $this->assertSame([600, 400], [$swipe->shotWidth, $swipe->shotHeight]);
        $this->assertStringStartsWith('studio/' . $uid . '/swipes/', $swipe->shotPath);
        Storage::disk('public')->assertExists($swipe->shotPath);
        $first = $swipe->shotPath;

        // the same post from another address form (m., other tracking): the same save, updated
        $res = $this->agent('POST', '/save', [
            'platform' => 'facebook',
            'url' => 'https://m.facebook.com/anee.io/posts/pfbid0abc123?mibextid=xyz',
            'text' => 'Stop guessing when to water. Here is how, longer now.',
            'newCategory' => 'carousels',
        ], ['shot' => $this->shot(500, 900)]);
        $res->assertOk()->assertJsonPath('data.updated', true)->assertJsonPath('data.category.name', 'carousels');
        $this->assertSame(1, StudioSwipe::active()->count());
        $swipe->refresh();
        $this->assertSame('Stop guessing when to water. Here is how, longer now.', $swipe->text);
        $this->assertSame('anee.io', $swipe->authorName, 'what the second save could not read is kept');
        $this->assertSame('Great hook', $swipe->note, 'no note sent: the note stays');
        $this->assertSame(['comments' => '12', 'shares' => '3'], $swipe->stats);
        Storage::disk('public')->assertMissing($first);
        Storage::disk('public')->assertExists($swipe->shotPath);
        $this->assertSame(900, $swipe->shotHeight);

        // a note sent empty clears it; another admin's category is not taken
        $other = StudioSwipeCategory::create(['usersId' => $this->admin('other@example.test')->id, 'name' => 'Theirs', 'delete_status' => 'active']);
        $this->agent('POST', '/save', ['url' => 'https://www.facebook.com/anee.io/posts/pfbid0abc123', 'note' => '', 'categoryId' => $other->id])->assertOk()
            ->assertJsonPath('data.category', null);
        $this->assertNull($swipe->fresh()->note);
        $this->assertNull($swipe->fresh()->categoryId);

        // "carousels" again in any case is the same category
        $this->agent('POST', '/categories', ['name' => 'Carousels'])->assertOk();
        $this->assertSame(2, StudioSwipeCategory::active()->forUser($uid)->count());
    }

    public function test_the_save_says_plainly_what_is_wrong(): void
    {
        $this->paired();
        $this->agent('POST', '/save', ['platform' => 'facebook'])->assertStatus(422)->assertJsonPath('error.message', 'Nothing to save: no address, words or screenshot came with it.');
        $this->agent('POST', '/save', ['platform' => 'myspace', 'url' => 'https://example.com'])->assertStatus(422)->assertJsonPath('error.message', 'That site is not one the swipe file knows.');
        $this->agent('POST', '/save', ['url' => 'https://example.com/a'], ['shot' => UploadedFile::fake()->create('x.pdf', 10, 'application/pdf')])
            ->assertStatus(422)->assertJsonPath('error.message', 'The screenshot must be a JPG, PNG or WebP picture.');
        $this->assertSame(0, StudioSwipe::count());

        // no address: the words keep it to one save
        $this->agent('POST', '/save', ['platform' => 'linkedin', 'text' => 'A long enough post about irrigation timing for farms.'])->assertOk()->assertJsonPath('data.updated', false);
        $this->agent('POST', '/save', ['platform' => 'linkedin', 'text' => "A long   enough post about\nirrigation timing for farms."])->assertOk()->assertJsonPath('data.updated', true);
        $this->assertSame(1, StudioSwipe::count());
    }

    public function test_the_extension_learns_which_posts_are_saved(): void
    {
        $this->paired();
        $cat = StudioSwipes::category($this->admin()->id, 'Hooks');
        StudioSwipes::save($this->admin()->id, ['platform' => 'x', 'url' => 'https://twitter.com/jt/status/123?s=20&t=abc', 'categoryId' => $cat->id, 'note' => 'Thread opener'], null, 'button');
        StudioSwipes::save($this->admin('other@example.test')->id, ['platform' => 'youtube', 'url' => 'https://www.youtube.com/watch?v=abc123&si=zz'], null, 'button');

        $res = $this->agent('POST', '/check', ['urls' => ['https://x.com/jt/status/123', 'https://www.youtube.com/watch?v=abc123', 'https://x.com/jt/status/999']])->assertOk();
        $mark = $res->json('data.saved')['https://x.com/jt/status/123'];
        $this->assertSame(['id', 'categoryId', 'category', 'note'], array_keys($mark));
        $this->assertSame(['Hooks', 'Thread opener'], [$mark['category'], $mark['note']]);
        $this->assertArrayNotHasKey('https://www.youtube.com/watch?v=abc123', $res->json('data.saved'), 'another admin\'s save is not mine');
        $this->assertArrayNotHasKey('https://x.com/jt/status/999', $res->json('data.saved'));
    }

    public function test_addresses_are_cleaned_so_the_same_post_is_one_save(): void
    {
        $c = fn ($u) => StudioSwipes::cleanUrl($u);
        $this->assertSame('https://www.facebook.com/permalink.php?id=9&story_fbid=1', $c('https://web.facebook.com/permalink.php?story_fbid=1&id=9&__cft__[0]=x&ref=y'));
        $this->assertSame('https://x.com/jt/status/1', $c('https://mobile.twitter.com/jt/status/1?s=20'));
        $this->assertSame('https://www.youtube.com/watch?v=abc', $c('https://m.youtube.com/watch?v=abc&si=q&feature=share'));
        $this->assertSame('https://www.instagram.com/p/C0de/', $c('https://instagram.com/p/C0de/?igsh=abc&utm_source=ig_web'));
        $this->assertSame('https://www.reddit.com/r/farming/comments/abc/x/', $c('https://old.reddit.com/r/farming/comments/abc/x/'));
        $this->assertSame('https://example.com/a?keep=1', $c('https://Example.com/a?keep=1&utm_campaign=z#frag'));
        $this->assertNull($c('javascript:alert(1)'));
        $this->assertNull($c('ftp://example.com/x'));
        $this->assertSame(StudioSwipes::keyOf($c('https://x.com/jt/status/1/'), null), StudioSwipes::keyOf($c('https://x.com/jt/status/1'), null));
    }

    public function test_the_page_lists_filters_and_keeps_each_admins_saves_apart(): void
    {
        $uid = $this->admin()->id;
        $hooks = StudioSwipes::category($uid, 'Hooks');
        $ads = StudioSwipes::category($uid, 'Ads');
        StudioSwipes::save($uid, ['platform' => 'facebook', 'url' => 'https://www.facebook.com/a/posts/1', 'text' => 'Water at dawn', 'categoryId' => $hooks->id], null, 'button');
        $this->travel(1)->minutes();
        StudioSwipes::save($uid, ['platform' => 'tiktok', 'url' => 'https://www.tiktok.com/@a/video/2', 'text' => 'Seedling hack', 'note' => 'copy the dawn idea', 'categoryId' => $ads->id], null, 'button');
        $this->travel(1)->minutes();
        StudioSwipes::save($uid, ['platform' => 'reddit', 'url' => 'https://www.reddit.com/r/x/comments/3/', 'title' => 'Soil test', 'postedAt' => '2026-11-20T08:00:00Z'], null, 'menu');
        StudioSwipes::save($this->admin('other@example.test')->id, ['platform' => 'facebook', 'url' => 'https://www.facebook.com/b/posts/9', 'text' => 'Not yours'], null, 'button');

        $this->actingAs($this->admin());
        $this->get(route('studio-swipes.index'))->assertOk()->assertSee('Swipe file')->assertSee('Make extension key')
            ->assertSee(route('studio-swipes.download'), false);

        $all = $this->getJson(route('studio-swipes.data'))->assertOk();
        $this->assertSame(['Soil test', 'Seedling hack', 'Water at dawn'], collect($all->json('data.items'))->map(fn ($i) => $i['title'] ?: $i['text'])->all());
        $all->assertJsonPath('data.counts.all', 3)->assertJsonPath('data.counts.none', 1)->assertJsonPath('data.categories.0.name', 'Hooks');
        $this->assertSame('Nov 20, 2026', $all->json('data.items.0.postedOn'));

        $ids = fn ($q) => collect($this->getJson(route('studio-swipes.data', $q))->json('data.items'))->pluck('platform')->all();
        $this->assertSame(['facebook'], $ids(['category' => $hooks->id]));
        $this->assertSame(['reddit'], $ids(['category' => 'none']));
        $this->assertSame(['tiktok'], $ids(['platform' => 'tiktok']));
        $this->assertSame(['tiktok', 'facebook'], $ids(['q' => 'dawn']), 'the note is searched too');
        $this->assertSame(['facebook', 'tiktok', 'reddit'], $ids(['sort' => 'old']));
        $this->assertSame(['reddit', 'tiktok', 'facebook'], $ids(['sort' => 'posted']));
        $first = StudioSwipe::where('platform', 'facebook')->forUser($uid)->first();
        $this->assertSame(['facebook', 'reddit', 'tiktok'], $ids(['open' => $first->id]), '?open= puts that save first');
    }

    public function test_saves_and_categories_are_changed_moved_and_removed_from_the_page(): void
    {
        $uid = $this->admin()->id;
        $this->actingAs($this->admin());
        [$swipe] = StudioSwipes::save($uid, ['platform' => 'instagram', 'url' => 'https://www.instagram.com/p/A1/', 'text' => 'Carousel about compost'], 'not a picture', 'button');
        $this->assertNull($swipe->shotPath, 'bytes that are not a picture are not kept');

        // a category, in any case once
        $this->postJson(route('studio-swipes.category'), ['action' => 'add', 'name' => 'Carousels'])->assertOk()->assertJsonPath('data.category.color', StudioSwipeCategory::COLORS[0]);
        $this->postJson(route('studio-swipes.category'), ['action' => 'add', 'name' => ' carousels '])->assertOk();
        $cat = StudioSwipeCategory::active()->forUser($uid)->sole();
        $hooks = StudioSwipes::category($uid, 'Hooks');
        $this->postJson(route('studio-swipes.category'), ['action' => 'rename', 'id' => $hooks->id, 'name' => 'CAROUSELS'])->assertStatus(422)->assertJsonPath('message', 'You have a category with that name already.');
        $this->postJson(route('studio-swipes.category'), ['action' => 'color', 'id' => $hooks->id, 'color' => 'red'])->assertStatus(422)->assertJsonPath('message', 'Pick one of the colours.');
        $this->postJson(route('studio-swipes.category'), ['action' => 'color', 'id' => $hooks->id, 'color' => '#DB2777'])->assertOk();
        $this->assertSame('#db2777', $hooks->fresh()->color);

        // the note and category of one save
        $this->postJson(route('studio-swipes.save'), ['id' => $swipe->id, 'categoryId' => $cat->id, 'note' => "Slide 1 hook\r\nthen the list"])->assertOk()
            ->assertJsonPath('data.item.category.name', 'Carousels')->assertJsonPath('data.categories.0.count', 1);
        $this->assertSame("Slide 1 hook\nthen the list", $swipe->fresh()->note);

        // a link by hand: its site from its address; the same link twice is one save
        $this->postJson(route('studio-swipes.save'), ['url' => 'not a link'])->assertStatus(422)->assertJsonPath('message', 'That is not a web address (it starts with https://).');
        $this->postJson(route('studio-swipes.save'), ['url' => 'https://youtu.be/xyz', 'title' => 'Shorts idea', 'newCategory' => 'Video ideas'])->assertOk()
            ->assertJsonPath('data.item.platform', 'youtube')->assertJsonPath('data.item.category.name', 'Video ideas')->assertJsonPath('data.updated', false);
        $this->postJson(route('studio-swipes.save'), ['url' => 'https://youtu.be/xyz'])->assertOk()->assertJsonPath('data.updated', true);
        $manual = StudioSwipe::where('platform', 'youtube')->sole();
        $this->assertSame('page', $manual->savedFrom);

        // moved together; another admin's saves are not touched
        $theirs = StudioSwipes::save($this->admin('other@example.test')->id, ['url' => 'https://example.com/theirs'], null, 'button')[0];
        $this->postJson(route('studio-swipes.action'), ['action' => 'move', 'ids' => [$swipe->id, $manual->id, $theirs->id], 'categoryId' => $hooks->id])->assertOk()
            ->assertJsonPath('message', '2 saves moved to Hooks');
        $this->assertSame($hooks->id, $swipe->fresh()->categoryId);
        $this->assertNull($theirs->fresh()->categoryId);
        $this->postJson(route('studio-swipes.action'), ['action' => 'delete', 'ids' => [$theirs->id]])->assertStatus(404);

        // a category removed: its saves stay, with none
        $this->postJson(route('studio-swipes.category'), ['action' => 'delete', 'id' => $hooks->id])->assertOk();
        $this->assertNull($swipe->fresh()->categoryId);
        $this->assertSame('deleted', $hooks->fresh()->delete_status);

        // removed with its screenshot
        [$shotted] = StudioSwipes::save($uid, ['url' => 'https://example.com/pic'], (string) $this->shot()->get(), 'menu');
        Storage::disk('public')->assertExists($shotted->shotPath);
        $path = $shotted->shotPath;
        $this->postJson(route('studio-swipes.action'), ['action' => 'delete', 'ids' => [$shotted->id]])->assertOk()->assertJsonPath('message', 'Removed');
        Storage::disk('public')->assertMissing($path);
        $this->assertSame('deleted', $shotted->fresh()->delete_status);
        // and saving the same post again starts a new save
        [$again, $before] = StudioSwipes::save($uid, ['url' => 'https://example.com/pic'], null, 'menu');
        $this->assertFalse($before);
        $this->assertNotSame($shotted->id, $again->id);
    }

    public function test_the_extension_download_carries_this_servers_address(): void
    {
        $this->actingAs($this->admin());
        $res = $this->get(route('studio-swipes.download'))->assertOk();
        $file = $res->baseResponse->getFile()->getPathname();
        $zip = new ZipArchive();
        $this->assertTrue($zip->open($file) === true);
        $root = StudioSwipeExtension::FOLDER_IN_ZIP . '/';
        foreach (['manifest.json', 'background.js', 'content.js', 'popup.html', 'popup.js', 'popup.css', 'icons/icon128.png'] as $name) {
            $this->assertNotFalse($zip->locateName($root . $name), $name . ' is in the download');
        }
        $this->assertStringContainsString('"serverUrl":"http://localhost"', (string) $zip->getFromName($root . 'config.js'));
        $manifest = json_decode((string) $zip->getFromName($root . 'manifest.json'), true);
        $this->assertSame('DS AXIS Swipe File', $manifest['name']);
        $this->assertSame(StudioSwipeExtension::version(), $manifest['version']);
        $zip->close();

        // the extension talks to this API with the key it was given, and never posts on a site
        $bg = (string) file_get_contents(resource_path('swipe-extension/background.js'));
        $this->assertStringContainsString("'/api/studio-swipe/v1'", $bg);
        $this->assertStringContainsString("'Authorization': 'Bearer ' + st.token", $bg);
        $content = (string) file_get_contents(resource_path('swipe-extension/content.js'));
        $this->assertStringContainsString("attachShadow({ mode: 'closed' })", $content);
        foreach (['facebook', 'instagram', 'linkedin', 'x', 'tiktok', 'youtube', 'reddit', 'pinterest', 'threads'] as $site) {
            $this->assertMatchesRegularExpression('/const ' . $site . ' = \{\s*id: \'' . $site . '\'/', $content, $site . ' is read');
        }
    }

    public function test_make_a_post_like_this_starts_the_ai_post_maker_from_the_save(): void
    {
        $uid = $this->admin()->id;
        [$swipe] = StudioSwipes::save($uid, ['platform' => 'linkedin', 'url' => 'https://www.linkedin.com/feed/update/urn:li:activity:7/', 'authorName' => 'Maria Santos',
            'text' => 'Three mistakes farmers make with drip lines.', 'note' => 'Numbered list, strong first line'], null, 'button');
        $theirs = StudioSwipes::save($this->admin('other@example.test')->id, ['url' => 'https://example.com/z', 'text' => 'Someone else\'s post words'], null, 'button')[0];

        $brief = $this->actingAs($this->admin())->get(route('studio-make.index', ['swipe' => $swipe->id]))->assertOk()->viewData('config')['preBrief'];
        $this->assertStringContainsString('from LinkedIn (by Maria Santos)', $brief);
        $this->assertStringContainsString('Three mistakes farmers make with drip lines.', $brief);
        $this->assertStringContainsString('Why I saved it: Numbered list, strong first line', $brief);
        $this->assertStringContainsString('Do not copy it.', $brief);
        $this->assertLessThanOrEqual(2000, mb_strlen($brief));

        $this->assertNull($this->get(route('studio-make.index', ['swipe' => $theirs->id]))->assertOk()->viewData('config')['preBrief']);
    }
}
