<?php

namespace Tests\Feature\Studio;

use App\Models\StudioLibraryFile;
use App\Models\StudioLibraryPost;
use App\Models\StudioMedia;
use App\Models\StudioPost;
use App\Models\StudioPostPillar;
use App\Models\StudioProject;
use App\Services\Studio\StudioPostLibrary;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;

/** The Post library: ready-made posts, their photos, the pages, designs from a file, scheduling, pillars. */
class StudioPostLibraryTest extends StudioTestCase
{
    private string $dir;

    protected function setUp(): void
    {
        parent::setUp();
        $this->dir = storage_path('framework/testing/studio-library-' . uniqid());
        config(['studio.library.starter_dir' => $this->dir, 'studio.library.history_dir' => $this->dir . '-history', 'studio.library.photo_gap_ms' => 0]);
        File::ensureDirectoryExists($this->dir . '/aneeio');
        File::put($this->dir . '/aneeio/batch-01.json', json_encode([
            $this->row('aneeio-edu-001', 'educational', ['label' => 'FARM LESSON', 'headline' => 'Test the *soil* first', 'sub' => 'Buy only what it needs.'], 'by'),
            $this->row('aneeio-tip-001', 'tips', ['label' => 'TIPS', 'headline' => 'Three *quick* checks', 'points' => ['One', 'Two', 'Three']], 'cc0'),
            $this->row('aneeio-quo-001', 'quotes', ['quote' => 'A line worth saving.', 'name' => 'anee.io', 'quoteType' => 'original'], 'pdm'),
            ['key' => 'aneeio-bad-001', 'pillar' => 'educational'], // no words: skipped
        ]));
        File::put($this->dir . '/aneeio/batch-02.json', json_encode([
            $this->row('aneeio-edu-001', 'educational', ['headline' => 'A repeated key'], 'by'), // already seen: skipped
            $this->row('aneeio-edu-002', 'educational', ['headline' => 'Second *lesson*'], 'by', 'https://evil.example.com/a.jpg'),
        ]));
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->dir);
        File::deleteDirectory($this->dir . '-history');
        parent::tearDown();
    }

    private function row(string $key, string $pillar, array $words, string $license, ?string $url = null): array
    {
        return [
            'key' => $key, 'pillar' => $pillar, 'title' => 'Title ' . $key, 'words' => $words,
            'thinking' => 'Why ' . $key, 'sources' => ['https://example.org/' . $key],
            'image' => [
                'ref' => 'ov:' . $key, 'provider' => 'Wikimedia Commons', 'title' => 'Photo ' . $key, 'creator' => 'Juan Dela Cruz',
                'license' => $license, 'licenseVersion' => $license === 'by' ? '4.0' : '', 'licenseUrl' => 'https://creativecommons.org/licenses/by/4.0/',
                'url' => $url ?: 'https://upload.wikimedia.org/wikipedia/commons/a/ab/' . $key . '.jpg', 'pageUrl' => 'https://commons.wikimedia.org/wiki/File:' . $key . '.jpg',
                'width' => 1920, 'height' => 1280,
                'credit' => 'Photo: Juan Dela Cruz / Wikimedia Commons, CC BY 4.0',
            ],
            'alt' => 'A photo for ' . $key,
            'captions' => ['facebook' => 'FB ' . $key, 'instagram' => 'IG ' . $key, 'linkedin' => 'LI ' . $key, 'x' => 'X ' . $key],
        ];
    }

    private function jpeg(int $w = 64, int $h = 48): string
    {
        $img = imagecreatetruecolor($w, $h);
        imagefill($img, 0, 0, imagecolorallocate($img, 40, 160, 90));
        ob_start();
        imagejpeg($img, null, 80);

        return (string) ob_get_clean();
    }

    public function test_ready_made_posts_load_once_with_a_file_and_caption_per_platform(): void
    {
        $this->assertSame(['aneeio' => 4], StudioPostLibrary::starterCounts());
        $admin = $this->admin();
        $res = $this->actingAs($admin)->postJson(route('studio-posts.starter'), ['brandId' => $this->brand()->id])->assertOk();
        $this->assertSame(4, $res->json('data.added'));

        $post = StudioLibraryPost::where('seedKey', 'aneeio-edu-001')->firstOrFail();
        $this->assertSame(['starter', 'educational', 'libtop', 'Test the *soil* first'], [$post->source, $post->pillar->pillarKey, $post->template, $post->words['headline']]);
        $this->assertSame('pending', $post->photo['status']);
        // a file per platform the company posts to (2026-12-09: X is off, Pinterest and Reddit came; their captions are made from Facebook's)
        $this->assertSame(['facebook', 'instagram', 'linkedin', 'pinterest', 'reddit'], $post->files->pluck('platform')->all());
        $this->assertSame(['ig_portrait', 'ig_portrait', 'li_square', 'pin', 'ig_portrait'], $post->files->pluck('sizeKey')->all());
        $this->assertSame(['FB aneeio-edu-001', 'FB aneeio-edu-001'], [$post->files->firstWhere('platform', 'pinterest')->caption, $post->files->firstWhere('platform', 'reddit')->caption]);
        $this->assertSame(['One', 'Two', 'Three'], StudioLibraryPost::where('seedKey', 'aneeio-tip-001')->first()->words['points']);
        $this->assertSame('libtop', StudioPostLibrary::templateFor('educational', 1));
        $this->assertSame('libsplit', StudioPostLibrary::templateFor('educational', 2));
        $this->assertSame('libtop', StudioPostLibrary::templateFor('educational', 4));

        // again: nothing new; a deleted ready-made post does not come back
        $post->update(['delete_status' => 'deleted']);
        $this->actingAs($admin)->postJson(route('studio-posts.starter'), ['brandId' => $this->brand()->id])->assertStatus(422);
        $this->assertSame(4, StudioLibraryPost::count());
        // another admin gets their own copies
        $this->actingAs($this->admin('other@example.test'))->postJson(route('studio-posts.starter'), ['brandId' => $this->brand()->id])->assertOk()->assertJsonPath('data.added', 4);
        // a company with no ready-made posts says so
        $this->actingAs($admin)->postJson(route('studio-posts.starter'), ['brandId' => $this->brand('johntugare')->id])->assertStatus(422)->assertJsonPath('message', 'There are no ready-made posts for John Tugare yet.');
    }

    public function test_opening_a_company_the_first_time_adds_its_ready_made_posts(): void
    {
        $admin = $this->admin();
        $data = $this->actingAs($admin)->getJson(route('studio-posts.data', ['brandId' => $this->brand()->id]))->assertOk()->json('data');
        $this->assertSame([4, 4, 4], [$data['total'], $data['loaded'], $data['photos']['waiting']]);
        $this->assertSame(20, StudioLibraryFile::count());

        // deleted ones stay deleted
        StudioLibraryPost::query()->update(['delete_status' => 'deleted']);
        $data = $this->actingAs($admin)->getJson(route('studio-posts.data', ['brandId' => $this->brand()->id]))->assertOk()->json('data');
        $this->assertSame([0, 4], [$data['total'], $data['loaded']]);
        $this->assertSame(4, StudioLibraryPost::count());

        // a company with no ready-made posts stays empty
        $data = $this->actingAs($admin)->getJson(route('studio-posts.data', ['brandId' => $this->brand('johntugare')->id]))->assertOk()->json('data');
        $this->assertSame([0, 0], [$data['total'], $data['loaded']]);
    }

    public function test_new_ready_made_posts_arrive_on_the_next_visit_without_bringing_deleted_ones_back(): void
    {
        $admin = $this->admin();
        $url = route('studio-posts.data', ['brandId' => $this->brand()->id]);
        $this->actingAs($admin)->getJson($url)->assertOk()->assertJsonPath('data.total', 4);
        StudioLibraryPost::where('seedKey', 'aneeio-tip-001')->update(['delete_status' => 'deleted']);

        $row = $this->row('aneeio-cel-025', 'ph_celebrations', ['label' => 'ARAW NG KALAYAAN', 'headline' => 'Happy *Independence* Day'], 'cc0');
        File::put($this->dir . '/aneeio/celebrations-2.json', json_encode([$row + ['occasion' => 'independence']]));
        $data = $this->actingAs($admin)->getJson($url)->assertOk()->json('data');
        $this->assertSame([4, 5], [$data['total'], $data['loaded']]);
        $this->assertSame(['deleted'], StudioLibraryPost::where('seedKey', 'aneeio-tip-001')->pluck('delete_status')->all());
    }

    public function test_ph_celebration_posts_know_their_celebration_and_come_in_one_list(): void
    {
        $this->assertSame('ph_celebrations', StudioPostLibrary::PILLAR_CODES['cel']);
        $pillar = StudioPostPillar::where('pillarKey', 'ph_celebrations')->firstOrFail();
        $this->assertSame(['PH celebrations', 'bx-party'], [$pillar->name, $pillar->icon]);
        File::put($this->dir . '/aneeio/celebrations-1.json', json_encode([
            $this->row('aneeio-cel-001', 'ph_celebrations', ['label' => 'HAPPY NEW YEAR', 'headline' => 'A *fresh* season'], 'cc0') + ['occasion' => 'newyear'],
            $this->row('aneeio-cel-048', 'ph_celebrations', ['label' => 'EID MUBARAK', 'headline' => 'Eid *Mubarak*'], 'cc0') + ['occasion' => 'eidfitr'],
            $this->row('aneeio-cel-053', 'ph_celebrations', ['label' => 'FIESTA', 'headline' => 'Happy *fiesta*'], 'cc0') + ['occasion' => 'no-such-day'],
        ]));
        $admin = $this->admin();
        $data = $this->actingAs($admin)->getJson(route('studio-posts.data', ['brandId' => $this->brand()->id, 'pillarId' => $pillar->id]))->assertOk()->json('data');
        $this->assertSame(3, $data['total']);
        $this->assertSame(['key' => 'newyear', 'name' => "New Year's Day", 'when' => ['md' => [1, 1]], 'tone' => 'festive', 'span' => 1, 'approx' => false], $data['posts'][0]['occasion']);
        $this->assertSame(['hijri' => [10, 1]], $data['posts'][1]['occasion']['when']);
        $this->assertTrue($data['posts'][1]['occasion']['approx']);
        $this->assertNull($data['posts'][2]['occasion']); // an unknown celebration is not kept
        $post = StudioLibraryPost::where('seedKey', 'aneeio-cel-001')->firstOrFail();
        $this->assertSame(['newyear', 'libfull'], [$post->occasion, $post->template]);
        $this->actingAs($admin)->get(route('studio-posts.item', ['id' => $post->id]))->assertOk()->assertSee('piOccasion');
        $this->assertNull(StudioPostLibrary::occasion('no-such-day'));
        $this->assertNull(StudioPostLibrary::occasion('fiesta')['when']);
    }

    public function test_a_rewrite_updates_only_the_copies_nobody_touched(): void
    {
        $brand = $this->brand();
        $brand->update(['website' => 'https://anee.io/']);
        $first = $this->row('aneeio-edu-002', 'educational', ['headline' => 'Second *lesson*'], 'by');
        $first['captions']['linkedin'] = "Read more: {website}\n\nAsk us.";
        File::put($this->dir . '/aneeio/batch-02.json', json_encode([$first]));
        $admin = $this->admin();
        $url = route('studio-posts.data', ['brandId' => $brand->id]);
        $this->actingAs($admin)->getJson($url)->assertOk()->assertJsonPath('data.total', 4);
        $this->assertSame("Read more: https://anee.io\n\nAsk us.", StudioLibraryPost::where('seedKey', 'aneeio-edu-002')->first()->files->firstWhere('platform', 'linkedin')->caption);

        // the version admins have is remembered, then the files are rewritten
        $this->assertSame(['aneeio' => 4], StudioPostLibrary::remember());
        $rows = [];
        foreach (['aneeio-edu-001', 'aneeio-tip-001', 'aneeio-quo-001'] as $key) {
            $post = StudioLibraryPost::where('seedKey', $key)->first();
            $rows[] = ['key' => $key, 'pillar' => $post->pillar->pillarKey, 'title' => $post->title,
                'words' => ['headline' => 'New *words* ' . $key] + ($key === 'aneeio-tip-001' ? ['points' => ['A', 'B', 'C']] : []) + ($key === 'aneeio-quo-001' ? ['quote' => 'New line.', 'name' => 'anee.io', 'quoteType' => 'original'] : []),
                'captions' => ['facebook' => 'New FB ' . $key, 'instagram' => 'New IG ' . $key, 'linkedin' => 'New LI ' . $key, 'x' => 'New X ' . $key]];
        }
        File::put($this->dir . '/aneeio/batch-01.json', json_encode($rows));
        $first['captions']['linkedin'] = "More here: {website}\n\nAsk us.";
        File::put($this->dir . '/aneeio/batch-02.json', json_encode([$first]));

        // what the admin changed: a caption edited, a file made into a design, a file scheduled
        $edu = StudioLibraryPost::where('seedKey', 'aneeio-edu-001')->first();
        $edu->files->firstWhere('platform', 'facebook')->update(['caption' => 'My own words']);
        $tip = StudioLibraryPost::where('seedKey', 'aneeio-tip-001')->first();
        $tip->files->firstWhere('platform', 'instagram')->update(['projectId' => 999]);
        $quo = StudioLibraryPost::where('seedKey', 'aneeio-quo-001')->first();
        $quo->files->firstWhere('platform', 'linkedin')->update(['lastScheduledAt' => now('Asia/Manila')]);

        $this->actingAs($admin)->getJson($url)->assertOk();
        $caption = fn (string $key, string $platform) => StudioLibraryPost::where('seedKey', $key)->first()->files->firstWhere('platform', $platform)->caption;
        $this->assertSame('New *words* aneeio-edu-001', $edu->fresh()->words['headline']);
        $this->assertSame(['My own words', 'New IG aneeio-edu-001'], [$caption('aneeio-edu-001', 'facebook'), $caption('aneeio-edu-001', 'instagram')]);
        $this->assertSame('Three *quick* checks', $tip->fresh()->words['headline']); // a design keeps the words it was made with
        $this->assertSame('New IG aneeio-tip-001', $caption('aneeio-tip-001', 'instagram')); // its captions still update
        $this->assertSame(['New line.', 'LI aneeio-quo-001', 'New FB aneeio-quo-001'], [$quo->fresh()->words['quote'], $caption('aneeio-quo-001', 'linkedin'), $caption('aneeio-quo-001', 'facebook')]);
        // Pinterest and Reddit follow the new Facebook caption, unless Facebook's was edited
        $this->assertSame(['New FB aneeio-quo-001', 'New FB aneeio-quo-001'], [$caption('aneeio-quo-001', 'pinterest'), $caption('aneeio-quo-001', 'reddit')]);
        $this->assertSame(['FB aneeio-edu-001', 'FB aneeio-edu-001'], [$caption('aneeio-edu-001', 'pinterest'), $caption('aneeio-edu-001', 'reddit')]);
        $this->assertSame("More here: https://anee.io\n\nAsk us.", $caption('aneeio-edu-002', 'linkedin')); // {website} matched through the brand's site

        // once per change of the files: an edit made after it is left alone
        $edu->files->firstWhere('platform', 'instagram')->update(['caption' => 'Mine again']);
        $this->actingAs($admin)->getJson($url)->assertOk();
        $this->assertSame('Mine again', $caption('aneeio-edu-001', 'instagram'));
        // other admins' copies are their own
        $this->assertSame(0, StudioPostLibrary::refreshStarter($this->admin('other@example.test')->id, $brand));
    }

    public function test_a_library_written_again_under_new_keys_takes_away_only_untouched_copies(): void
    {
        $brand = $this->brand();
        $admin = $this->admin();
        $url = route('studio-posts.data', ['brandId' => $brand->id]);
        $this->actingAs($admin)->getJson($url)->assertOk()->assertJsonPath('data.total', 4);

        // the version admins have is remembered, then the files are written again under new keys
        $this->assertSame(['aneeio' => 4], StudioPostLibrary::remember());
        File::delete($this->dir . '/aneeio/batch-02.json');
        File::put($this->dir . '/aneeio/batch-01.json', json_encode([
            ['key' => 'aneeio-v2-edu-001', 'pillar' => 'educational', 'title' => 'New one', 'words' => ['label' => 'NEW', 'headline' => 'A *new* lesson'], 'captions' => ['facebook' => 'New FB']],
            ['key' => 'aneeio-v2-tip-001', 'pillar' => 'tips', 'title' => 'New tips', 'words' => ['headline' => 'New *tips*', 'points' => ['A', 'B', 'C']], 'captions' => ['facebook' => 'New FB tips']],
        ]));

        // what the admin changed or used stays: a caption edited, a file scheduled, a post tagged Custom
        $edu = StudioLibraryPost::where('seedKey', 'aneeio-edu-001')->first();
        $edu->files->firstWhere('platform', 'linkedin')->update(['caption' => 'My own words']);
        $quo = StudioLibraryPost::where('seedKey', 'aneeio-quo-001')->first();
        $quo->files->firstWhere('platform', 'facebook')->update(['lastScheduledAt' => now('Asia/Manila')]);
        $edu2 = StudioLibraryPost::where('seedKey', 'aneeio-edu-002')->first();
        $edu2->update(['custom' => true]);

        $data = $this->actingAs($admin)->getJson($url)->assertOk()->json('data');
        $status = fn (string $key) => StudioLibraryPost::where('seedKey', $key)->value('delete_status');
        $this->assertSame(['deleted', 'active', 'active', 'active'], [$status('aneeio-tip-001'), $status('aneeio-edu-001'), $status('aneeio-quo-001'), $status('aneeio-edu-002')]);
        $this->assertSame(['active', 'active'], [$status('aneeio-v2-edu-001'), $status('aneeio-v2-tip-001')]);
        $this->assertSame(5, $data['total']);
        // no photo in the new files: none is waited for
        $this->assertNull(StudioLibraryPost::where('seedKey', 'aneeio-v2-edu-001')->value('photo'));

        // once per change of the files, and another admin's copies are their own
        $this->assertSame(0, StudioPostLibrary::retireStarter($this->admin('other@example.test')->id, $brand));
        $this->actingAs($admin)->getJson($url)->assertOk()->assertJsonPath('data.total', 5);
    }

    public function test_a_company_can_have_its_own_templates_per_pillar(): void
    {
        // 2026-12-24: John Tugare's posts are words on his facets look (studio-design-library.js libw*)
        $this->assertSame('libwhead', StudioPostLibrary::templateFor('educational', 1, 'johntugare'));
        $this->assertSame('libwpanel', StudioPostLibrary::templateFor('educational', 2, 'johntugare'));
        $this->assertSame('libwquote', StudioPostLibrary::templateFor('quotes', 3, 'johntugare'));
        $this->assertSame('libwmyth', StudioPostLibrary::templateFor('myth_fact', 1, 'johntugare'));
        $this->assertSame('libwhead', StudioPostLibrary::templateFor('a_new_pillar', 1, 'johntugare'));
        // other companies keep the shared list
        $this->assertSame('libtop', StudioPostLibrary::templateFor('educational', 1, 'aneeio'));
        $this->assertSame('libquote2', StudioPostLibrary::templateFor('quotes', 2));

        File::ensureDirectoryExists($this->dir . '/johntugare');
        File::put($this->dir . '/johntugare/batch-01.json', json_encode([
            ['key' => 'johntugare-v2-edu-001', 'pillar' => 'educational', 'title' => 'GEO', 'words' => ['label' => 'GEO', 'headline' => 'Get *cited* by AI answers', 'sub' => 'Answer one question per page.'], 'captions' => ['facebook' => 'FB']],
            ['key' => 'johntugare-v2-tip-001', 'pillar' => 'tips', 'title' => 'Tips', 'words' => ['headline' => 'Three *SEO* fixes', 'points' => ['One', 'Two', 'Three']], 'captions' => ['facebook' => 'FB']],
        ]));
        $jt = $this->brand('johntugare');
        $this->actingAs($this->admin())->getJson(route('studio-posts.data', ['brandId' => $jt->id]))->assertOk()->assertJsonPath('data.total', 2);
        $this->assertSame(['libwhead', 'libwtips'], StudioLibraryPost::where('brandId', $jt->id)->orderBy('id')->pluck('template')->all());
        $this->assertSame(0, StudioLibraryPost::where('brandId', $jt->id)->whereNotNull('photo')->count());
        // a post made by hand for him takes his templates too
        $pillar = StudioPostPillar::where('pillarKey', 'quotes')->first();
        $id = $this->actingAs($this->admin())->postJson(route('studio-posts.create'), ['brandId' => $jt->id, 'pillarId' => $pillar->id, 'headline' => 'No AI for AI\'s sake.'])->assertOk()->json('data.id');
        $this->assertSame('libwquote', StudioLibraryPost::find($id)->template);
    }

    public function test_touristguide_ph_has_its_own_ready_made_posts_with_more_trivia_on_its_trivia_cards(): void
    {
        // 2027-01-02: the real files of database/data/studio-library/touristguideph
        config(['studio.library.starter_dir' => database_path('data/studio-library')]);
        $posts = StudioPostLibrary::starterPosts('touristguideph');
        $this->assertGreaterThanOrEqual(50, count($posts));

        $codes = StudioPostLibrary::PILLAR_CODES;
        $hosts = (array) config('studio.library.photo_hosts');
        $byPillar = [];
        foreach ($posts as $p) {
            $this->assertMatchesRegularExpression('/^touristguideph-([a-z]{3})-\d{3}$/', $p['key']);
            $code = explode('-', $p['key'])[1];
            $this->assertSame($codes[$code] ?? null, $p['pillar'], $p['key'] . ': its key names another pillar');
            $this->assertNotSame('', trim((string) ($p['captions']['facebook'] ?? '')), $p['key'] . ' has no Facebook caption');
            if (($p['words']['quoteType'] ?? '') !== 'original') { // a quote of its own has no source
                $this->assertNotEmpty($p['sources'] ?? [], $p['key'] . ' says where its facts come from');
            }
            if (! empty($p['image']['url'])) {
                $host = (string) parse_url($p['image']['url'], PHP_URL_HOST);
                $this->assertTrue(collect($hosts)->contains(fn ($h) => $host === $h || str_ends_with($host, '.' . $h)), $p['key'] . ': photo from ' . $host);
            }
            $byPillar[$p['pillar']] = ($byPillar[$p['pillar']] ?? 0) + 1;
        }
        // more trivia than any other pillar
        arsort($byPillar);
        $this->assertSame('trivia', array_key_first($byPillar));

        // its trivia posts take its own trivia cards, the other companies the shared list
        $this->assertSame(['libttri', 'libttri2', 'libttri'], [
            StudioPostLibrary::templateFor('trivia', 1, 'touristguideph'),
            StudioPostLibrary::templateFor('trivia', 2, 'touristguideph'),
            StudioPostLibrary::templateFor('trivia', 3, 'touristguideph'),
        ]);
        $this->assertSame('libtop', StudioPostLibrary::templateFor('trivia', 1, 'aneeio'));

        $tg = $this->brand('touristguideph');
        $this->actingAs($this->admin())->getJson(route('studio-posts.data', ['brandId' => $tg->id]))->assertOk()
            ->assertJsonPath('data.loaded', count($posts));
        $trivia = StudioPostPillar::where('pillarKey', 'trivia')->value('id');
        $this->assertNotNull($trivia, 'the Trivia pillar is there for every company');
        $this->assertSame(['libttri', 'libttri2'], StudioLibraryPost::where('brandId', $tg->id)->where('pillarId', $trivia)
            ->distinct()->orderBy('template')->pluck('template')->all());
    }

    public function test_a_caption_names_the_companys_current_website(): void
    {
        $caps = ['linkedin' => "Fix the first screen.\n\nMore on my site: {website}\n\nDoes yours pass?", 'x' => 'No link here.'];
        $this->assertSame("Fix the first screen.\n\nMore on my site: https://johntugare.com\n\nDoes yours pass?", StudioPostLibrary::withWebsite($caps, 'https://johntugare.com/')['linkedin']);
        // no website on the brand: the line that names it is left out
        $this->assertSame(['linkedin' => "Fix the first screen.\n\nDoes yours pass?", 'x' => 'No link here.'], StudioPostLibrary::withWebsite($caps, ''));
    }

    public function test_photos_are_copied_into_the_library_with_their_credit_and_only_from_allowed_hosts(): void
    {
        $admin = $this->admin();
        StudioPostLibrary::loadStarter($admin->id, $this->brand());
        // a fresh response each time (a downloaded body is streamed into a file once)
        Http::fake(['upload.wikimedia.org/*' => fn () => Http::response($this->jpeg(), 200, ['Content-Type' => 'image/jpeg'])]);

        $res = $this->actingAs($admin)->postJson(route('studio-posts.photos'))->assertOk();
        $this->assertSame([3, 1, 0], [$res->json('data.done'), $res->json('data.failed'), $res->json('data.left')]);

        $post = StudioLibraryPost::where('seedKey', 'aneeio-edu-001')->first();
        $media = StudioMedia::findOrFail($post->photoMediaId);
        $this->assertSame(['image', 'stock', 'ready', 64, 48, 'image/jpeg'], [$media->kind, $media->source, $media->status, $media->width, $media->height, $media->mime]);
        $this->assertSame('Photo: Juan Dela Cruz / Wikimedia Commons, CC BY 4.0', $media->meta['attribution']);
        $this->assertSame('CC BY 4.0', $media->meta['license']);
        $this->assertNotNull($media->thumbPath);
        $this->assertSame('Free photo', $media->toLibrary()['sourceLabel']);
        // CC0 and public domain need no credit
        $cc0 = StudioMedia::find(StudioLibraryPost::where('seedKey', 'aneeio-tip-001')->first()->photoMediaId);
        $this->assertNull($cc0->meta['attribution']);
        // a host that is not on the list is never asked
        $bad = StudioLibraryPost::where('seedKey', 'aneeio-edu-002')->first();
        $this->assertSame('failed', $bad->photo['status']);
        Http::assertNotSent(fn ($r) => str_contains($r->url(), 'evil.example.com'));
        Http::assertSentCount(3);

        // the same photo for another post is not downloaded twice
        $again = StudioPostLibrary::copyPhoto($admin->id, $post->photo);
        $this->assertSame($media->id, $again->id);
        Http::assertSentCount(3);
    }

    public function test_a_photo_that_fails_is_tried_again_later_and_studio_run_ai_copies_them(): void
    {
        $admin = $this->admin();
        StudioPostLibrary::loadStarter($admin->id, $this->brand());
        $calls = 0;
        Http::fake(['upload.wikimedia.org/*' => function () use (&$calls) {
            return ++$calls <= 3 ? Http::response('oops', 500) : Http::response($this->jpeg(), 200);
        }]);

        $first = StudioPostLibrary::fetchPhotos(10);
        $this->assertSame(0, $first['done']);
        $post = StudioLibraryPost::where('seedKey', 'aneeio-edu-001')->first();
        $this->assertSame(['pending', 1], [$post->photo['status'], $post->photo['tries']]);
        $this->assertNotEmpty($post->photo['nextAt']);
        // not before its time
        $this->assertSame(0, StudioPostLibrary::fetchPhotos(10)['done']);

        $this->travel(6)->minutes();
        Artisan::call('studio:run', ['--ai' => true]);
        $this->assertStringContainsString('Post library photos: copied 3', Artisan::output());
        $this->assertNotNull($post->fresh()->photoMediaId);
    }

    public function test_a_busy_photo_site_pauses_every_copy_without_using_up_tries(): void
    {
        $admin = $this->admin();
        StudioPostLibrary::loadStarter($admin->id, $this->brand());
        $calls = 0;
        Http::fake(['upload.wikimedia.org/*' => function () use (&$calls) {
            return ++$calls === 1 ? Http::response('slow down', 429, ['Retry-After' => '300']) : Http::response($this->jpeg(), 200);
        }]);

        // the first answer is 429: the run stops at once and nothing else is asked for
        $this->assertSame(['done' => 0, 'failed' => 0, 'left' => 4], StudioPostLibrary::fetchPhotos(10)); // 4: one of them is from a host never downloaded from
        $this->assertSame(1, $calls);
        $post = StudioLibraryPost::where('seedKey', 'aneeio-edu-001')->first();
        $this->assertSame(['pending', 0, 1], [$post->photo['status'], $post->photo['tries'], $post->photo['busy']]);
        // paused for the Retry-After time
        $this->travel(4)->minutes();
        $this->assertSame(0, StudioPostLibrary::fetchPhotos(10)['done']);
        $this->assertSame(1, $calls);
        $this->travel(2)->minutes();
        $this->assertSame(3, StudioPostLibrary::fetchPhotos(10)['done']);
    }

    public function test_the_pages_list_filter_and_open_a_companys_posts(): void
    {
        $admin = $this->admin();
        StudioPostLibrary::loadStarter($admin->id, $this->brand());
        $edu = StudioPostPillar::where('pillarKey', 'educational')->first();

        $this->actingAs($admin)->get(route('studio-posts.index'))->assertOk()->assertSee('STUDIO_DESIGN', false)
            ->assertSeeInOrder(['studio-design.js?v=', 'studio-design-library.js?v=', 'studio-posts.js?v='], false);

        $data = $this->actingAs($admin)->getJson(route('studio-posts.data', ['brandId' => $this->brand()->id]))->assertOk()->json('data');
        $this->assertSame(4, $data['total']);
        $this->assertSame(4, $data['counts']['all']);
        $this->assertSame(2, $data['counts'][(string) $edu->id]);
        $this->assertSame(4, $data['photos']['waiting']);
        $this->assertSame(1, $this->actingAs($admin)->getJson(route('studio-posts.data', ['brandId' => $this->brand()->id, 'q' => 'quick']))->json('data.total'));
        $this->assertSame(2, $this->actingAs($admin)->getJson(route('studio-posts.data', ['brandId' => $this->brand()->id, 'pillarId' => $edu->id]))->json('data.total'));
        $this->assertSame(0, $this->actingAs($admin)->getJson(route('studio-posts.data', ['brandId' => $this->brand()->id, 'filter' => 'scheduled']))->json('data.total'));
        // another admin sees none of them: opening the company adds their own copies
        $other = $this->admin('other@example.test');
        $this->assertSame(4, $this->actingAs($other)->getJson(route('studio-posts.data', ['brandId' => $this->brand()->id]))->json('data.total'));
        $this->assertSame([4, 4], [StudioLibraryPost::forUser($admin->id)->count(), StudioLibraryPost::forUser($other->id)->count()]);

        $post = StudioLibraryPost::where('seedKey', 'aneeio-edu-001')->first();
        $this->actingAs($admin)->get(route('studio-posts.item', ['id' => $post->id]))->assertOk()->assertSee('studio-post-item.js?v=', false)->assertSee('Test the *soil* first');
        $this->actingAs($admin)->getJson(route('studio-posts.item', ['id' => $post->id, 'json' => 1]))->assertOk()->assertJsonPath('data.post.files.0.caption', 'FB aneeio-edu-001');
        $this->actingAs($this->admin('other@example.test'))->get(route('studio-posts.item', ['id' => $post->id]))->assertRedirect(route('studio-posts.index'));
    }

    public function test_a_post_saves_its_words_captions_and_pillar(): void
    {
        $admin = $this->admin();
        StudioPostLibrary::loadStarter($admin->id, $this->brand());
        $post = StudioLibraryPost::where('seedKey', 'aneeio-edu-001')->first();
        $opinion = StudioPostPillar::where('pillarKey', 'critical_opinion')->first();
        $fb = $post->files->firstWhere('platform', 'facebook');

        $this->actingAs($admin)->postJson(route('studio-posts.save'), [
            'id' => $post->id, 'title' => 'New title', 'pillarId' => $opinion->id,
            'words' => ['label' => 'HOT TAKE', 'headline' => 'Guessing is *expensive*', 'sub' => '', 'junk' => 'dropped', 'points' => ['', ' ']],
            'thinking' => 'Because.', 'sources' => ['https://a.example', ''], 'alt' => 'Soil.',
            'files' => [['id' => $fb->id, 'caption' => 'A new caption']],
        ])->assertOk()->assertJsonPath('data.words.headline', 'Guessing is *expensive*');
        $post->refresh();
        $this->assertSame(['label' => 'HOT TAKE', 'headline' => 'Guessing is *expensive*'], $post->words);
        $this->assertSame([$opinion->id, ['https://a.example']], [$post->pillarId, $post->sources]);
        $this->assertSame('A new caption', $fb->fresh()->caption);

        $this->actingAs($admin)->postJson(route('studio-posts.save'), ['id' => $post->id, 'title' => 'x', 'pillarId' => $opinion->id, 'words' => ['label' => 'ONLY A LABEL']])
            ->assertStatus(422)->assertJsonPath('message', 'The post needs a headline (or a quote) on its picture.');
        $this->actingAs($this->admin('other@example.test'))->postJson(route('studio-posts.save'), ['id' => $post->id, 'title' => 'x', 'pillarId' => $opinion->id, 'words' => ['headline' => 'x']])->assertStatus(404);
    }

    public function test_a_file_opens_as_a_design_once_and_scheduling_is_recorded(): void
    {
        $admin = $this->admin();
        StudioPostLibrary::loadStarter($admin->id, $this->brand());
        $post = StudioLibraryPost::where('seedKey', 'aneeio-edu-001')->first();
        $ig = $post->files->firstWhere('platform', 'instagram');
        $doc = json_encode(['version' => 2, 'width' => 1080, 'height' => 1350, 'template' => 'libtop', 'bg' => ['kit' => true], 'layers' => [['id' => 'a', 'type' => 'text', 'role' => 'headline', 'text' => 'Hi']]]);

        $res = $this->actingAs($admin)->postJson(route('studio-posts.action'), ['id' => $post->id, 'action' => 'design', 'fileId' => $ig->id, 'doc' => $doc])->assertOk();
        $project = StudioProject::findOrFail($res->json('data.projectId'));
        $this->assertSame(['design', 'ig_portrait', 1350, $this->brand()->id], [$project->kind, $project->presetKey, $project->height, $project->brandId]);
        $this->assertSame('Title aneeio-edu-001 · Instagram', $project->name);
        // the second time it opens the same design
        $this->actingAs($admin)->postJson(route('studio-posts.action'), ['id' => $post->id, 'action' => 'design', 'fileId' => $ig->id, 'doc' => $doc])->assertJsonPath('data.projectId', $project->id);
        $this->assertSame(1, StudioProject::where('kind', 'design')->count());
        $this->actingAs($admin)->postJson(route('studio-posts.action'), ['id' => $post->id, 'action' => 'design', 'fileId' => $post->files->firstWhere('platform', 'pinterest')->id, 'doc' => '{"no":1}'])->assertStatus(422);

        // the grid marks it edited
        $this->assertSame(1, $this->actingAs($admin)->getJson(route('studio-posts.data', ['brandId' => $this->brand()->id, 'filter' => 'edited']))->json('data.total'));

        // scheduled from the page: the files remember their export and Scheduler post
        $media = $this->media('image');
        $sp = StudioPost::create(['usersId' => $admin->id, 'brandId' => $this->brand()->id, 'mediaId' => $media->id, 'caption' => 'c', 'status' => 'scheduled', 'scheduledAt' => now('Asia/Manila')->addDay(), 'delete_status' => 'active']);
        $out = $this->actingAs($admin)->postJson(route('studio-posts.action'), ['id' => $post->id, 'action' => 'scheduled', 'media' => [$ig->id => $media->id], 'postFor' => [$ig->id => $sp->id]])->assertOk();
        $this->assertSame([$media->id, $sp->id], [$ig->fresh()->mediaId, $ig->fresh()->lastPostId]);
        $this->assertSame(1, $post->fresh()->timesScheduled);
        $this->assertSame('scheduled', collect($out->json('data.files'))->firstWhere('platform', 'instagram')['lastPost']['status']);
        $this->assertSame(1, $this->actingAs($admin)->getJson(route('studio-posts.data', ['brandId' => $this->brand()->id, 'filter' => 'scheduled']))->json('data.total'));

        // back to the words: the design stays a project
        $this->actingAs($admin)->postJson(route('studio-posts.action'), ['id' => $post->id, 'action' => 'resetDesign', 'fileId' => $ig->id])->assertOk();
        $this->assertNull($ig->fresh()->projectId);
        $this->assertSame('active', $project->fresh()->delete_status);
    }

    public function test_the_designer_gets_the_photos_a_design_uses_even_old_ones(): void
    {
        $admin = $this->admin();
        $old = $this->media('image', 100, ['source' => 'stock']);
        for ($i = 0; $i < 121; $i++) {
            StudioMedia::create(['usersId' => $admin->id, 'kind' => 'image', 'source' => 'upload', 'name' => 'n' . $i, 'path' => 'x/' . $i . '.jpg', 'mime' => 'image/jpeg', 'status' => 'ready', 'delete_status' => 'active']);
        }
        $project = StudioProject::create(['usersId' => $admin->id, 'kind' => 'design', 'name' => 'D', 'presetKey' => 'ig_portrait', 'width' => 1080, 'height' => 1350, 'fps' => 30,
            'timeline' => json_encode(['layers' => [['id' => 'p', 'type' => 'image', 'role' => 'photo', 'mediaId' => $old->id]]]), 'delete_status' => 'active']);

        $config = $this->actingAs($admin)->get(route('studio-design.index', ['id' => $project->id]))->assertOk()->viewData('config');
        $this->assertContains($old->id, collect($config['photos'])->pluck('id')->all());
    }

    public function test_new_posts_duplicates_files_and_photos(): void
    {
        $admin = $this->admin();
        $quotes = StudioPostPillar::where('pillarKey', 'quotes')->first();
        $res = $this->actingAs($admin)->postJson(route('studio-posts.create'), ['brandId' => $this->brand()->id, 'pillarId' => $quotes->id, 'headline' => 'Plant early.', 'platforms' => ['facebook', 'pinterest', 'x', 'tiktok']])->assertOk();
        $post = StudioLibraryPost::findOrFail($res->json('data.id'));
        $this->assertSame(['manual', ['quote' => 'Plant early.', 'name' => 'anee.io'], 'libquote'], [$post->source, $post->words, $post->template]);
        $this->assertSame(['facebook', 'pinterest'], $post->files->pluck('platform')->all());

        $this->actingAs($admin)->postJson(route('studio-posts.action'), ['id' => $post->id, 'action' => 'addFile', 'platform' => 'linkedin'])->assertOk();
        $this->actingAs($admin)->postJson(route('studio-posts.action'), ['id' => $post->id, 'action' => 'addFile', 'platform' => 'linkedin'])->assertStatus(422);
        $this->assertSame(3, $post->files()->count());
        $this->actingAs($admin)->postJson(route('studio-posts.action'), ['id' => $post->id, 'action' => 'removeFile', 'fileId' => $post->files()->where('platform', 'pinterest')->first()->id])->assertOk();
        $this->assertSame(['facebook', 'linkedin'], $post->files()->pluck('platform')->all());

        $copy = $this->actingAs($admin)->postJson(route('studio-posts.action'), ['id' => $post->id, 'action' => 'duplicate'])->assertOk()->json('data.id');
        $copy = StudioLibraryPost::find($copy);
        $this->assertSame(['copy', 'Copy of Plant early.', 2], [$copy->source, $copy->title, $copy->files()->count()]);

        $mine = $this->media('image');
        $this->actingAs($admin)->postJson(route('studio-posts.action'), ['id' => $post->id, 'action' => 'setPhoto', 'mediaId' => $mine->id])->assertOk()->assertJsonPath('data.photo.mediaId', $mine->id);
        $video = $this->media('video');
        $this->actingAs($admin)->postJson(route('studio-posts.action'), ['id' => $post->id, 'action' => 'setPhoto', 'mediaId' => $video->id])->assertStatus(422);

        $this->actingAs($admin)->postJson(route('studio-posts.action'), ['id' => $post->id, 'action' => 'delete'])->assertOk();
        $this->assertSame('deleted', $post->fresh()->delete_status);
        $this->actingAs($admin)->postJson(route('studio-posts.action'), ['id' => $post->id, 'action' => 'duplicate'])->assertStatus(404);
    }

    public function test_pillars_can_be_added_renamed_and_only_deleted_when_empty(): void
    {
        $admin = $this->admin();
        $this->assertSame(10, StudioPostPillar::count()); // the 8 pillars of 2026-12-07 + PH celebrations + Trivia (2027-01-02)
        $list = $this->actingAs($admin)->postJson(route('studio-posts.pillar'), ['op' => 'add', 'name' => 'Behind the scenes', 'color' => '#123456'])->assertOk()->json('data');
        $new = collect($list)->firstWhere('name', 'Behind the scenes');
        $this->assertSame(['behind_the_scenes', '#123456'], [$new['key'], $new['color']]);
        $again = collect($this->actingAs($admin)->postJson(route('studio-posts.pillar'), ['op' => 'add', 'name' => 'Behind the scenes'])->json('data'))->where('name', 'Behind the scenes')->pluck('key')->all();
        $this->assertSame(['behind_the_scenes', 'behind_the_scenes_2'], $again);

        $this->actingAs($admin)->postJson(route('studio-posts.pillar'), ['op' => 'rename', 'id' => $new['id'], 'name' => 'BTS', 'color' => 'red'])->assertStatus(422);
        $this->actingAs($admin)->postJson(route('studio-posts.pillar'), ['op' => 'rename', 'id' => $new['id'], 'name' => 'BTS'])->assertOk();
        $this->assertSame(['BTS', '#123456'], [StudioPostPillar::find($new['id'])->name, StudioPostPillar::find($new['id'])->color]);

        StudioPostLibrary::loadStarter($admin->id, $this->brand());
        $edu = StudioPostPillar::where('pillarKey', 'educational')->first();
        $this->actingAs($admin)->postJson(route('studio-posts.pillar'), ['op' => 'delete', 'id' => $edu->id])->assertStatus(422);
        $this->actingAs($admin)->postJson(route('studio-posts.pillar'), ['op' => 'delete', 'id' => $new['id']])->assertOk();
        $this->assertSame('deleted', StudioPostPillar::find($new['id'])->delete_status);
    }
}
