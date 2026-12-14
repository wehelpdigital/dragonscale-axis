<?php

namespace Tests\Feature\Studio;

use App\Models\StudioLibraryFile;
use App\Models\StudioLibraryPost;
use App\Models\StudioMedia;
use App\Models\StudioPost;
use App\Models\StudioPostPillar;
use App\Models\StudioSetting;
use App\Services\Studio\StudioPostLibrary;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;

/**
 * 2026-12-09: the AI post maker (/studio-make: a photo, a company and a
 * prompt → designs and captions per platform → saved to the Post library)
 * and a post's reel (its design as a 9:16 video, a file per reel platform).
 */
class StudioPostMakerTest extends StudioTestCase
{
    private function claude(array $json): void
    {
        StudioSetting::put('ai.claude.key', 'sk-ant-test', true);
        Http::fake(['api.anthropic.com/*' => Http::response(['content' => [['type' => 'text', 'text' => json_encode($json)]], 'stop_reason' => 'end_turn'])]);
    }

    private function photo(): StudioMedia
    {
        $img = imagecreatetruecolor(1600, 900);
        imagefill($img, 0, 0, imagecolorallocate($img, 40, 160, 90));
        ob_start();
        imagejpeg($img, null, 80);
        $bytes = (string) ob_get_clean();
        $path = 'studio/' . $this->admin()->id . '/test/' . uniqid() . '.jpg';
        Storage::disk('public')->put($path, $bytes);

        return StudioMedia::create(['usersId' => $this->admin()->id, 'kind' => 'image', 'source' => 'upload', 'name' => 'field.jpg', 'path' => $path, 'mime' => 'image/jpeg',
            'sizeBytes' => strlen($bytes), 'width' => 1600, 'height' => 900, 'status' => 'ready', 'delete_status' => 'active']);
    }

    private function reel(array $meta = []): StudioMedia
    {
        return $this->media('video', 2000, ['width' => 1080, 'height' => 1920, 'durationMs' => 8000, 'meta' => array_merge(['presetKey' => 'story'], $meta)]);
    }

    public function test_the_page_knows_each_companys_files_reels_and_captions(): void
    {
        $res = $this->actingAs($this->admin())->get(route('studio-make.index', ['brand' => $this->brand()->id]))->assertOk()
            ->assertSeeInOrder(['studio-design-library.js?v=', 'studio-reel.js?v=', 'studio-make.js?v='], false);
        $config = $res->viewData('config');
        $companies = collect($config['companies'])->keyBy('key');
        $this->assertSame($this->brand()->id, $config['preBrand']);
        $this->assertSame(['facebook', 'instagram', 'youtube', 'tiktok'], $companies['aneeio']['reels']);
        $this->assertSame(['facebook', 'instagram', 'linkedin', 'pinterest', 'reddit', 'youtube', 'tiktok'], $companies['aneeio']['captions']);
        // John Tugare: his own profile, no YouTube or TikTok
        $this->assertTrue($companies['johntugare']['personal']);
        $this->assertSame(['facebook', 'instagram', 'linkedin'], $companies['johntugare']['files']);
        $this->assertSame(['facebook', 'instagram'], $companies['johntugare']['reels']);
        $this->assertFalse($config['aiReady']);
        $this->assertArrayHasKey('makeIdeas', $config['routes']);

        // a photo from the library to start with
        $photo = $this->photo();
        $config = $this->actingAs($this->admin())->get(route('studio-make.index', ['photo' => $photo->id]))->assertOk()->viewData('config');
        $this->assertSame($photo->id, $config['prePhoto']['id']);
        $this->assertContains($photo->id, collect($config['photos'])->pluck('id')->all());
    }

    public function test_ideas_look_at_the_photo_and_come_back_as_clean_words(): void
    {
        $photo = $this->photo();
        $this->claude(['title' => 'Soil test *post*', 'alt' => 'A green field.', 'ideas' => [
            ['type' => 'statement', 'pillar' => 'educational', 'angle' => 'Saves money', 'words' => ['label' => 'farm lesson', 'headline' => 'Test the soil before you plant', 'sub' => 'Buy only what it *needs*.', 'cta' => 'ignored']],
            ['type' => 'tips', 'pillar' => 'nope', 'words' => ['label' => 'TIPS', 'headline' => 'Three *quick* checks', 'points' => ['One', 'Two', 'Three', 'Four']]],
            ['type' => 'quote', 'pillar' => 'quotes', 'words' => ['quote' => 'A line worth saving.']],
            ['type' => 'statement', 'words' => ['label' => 'NO HEADLINE']],
        ]]);

        $data = $this->actingAs($this->admin())->postJson(route('studio-make.ideas'), [
            'brandId' => $this->brand()->id, 'brief' => 'Why farmers should test the soil first', 'mediaId' => $photo->id,
        ])->assertOk()->json('data');

        $this->assertSame('Soil test post', $data['title']);
        $this->assertSame('A green field.', $data['alt']);
        $this->assertCount(3, $data['ideas'], 'an idea with no headline is left out');
        [$a, $b, $c] = $data['ideas'];
        $this->assertSame(['label' => 'FARM LESSON', 'headline' => 'Test the soil before you *plant*', 'sub' => 'Buy only what it needs.'], $a['words']);
        $this->assertSame(['tips', 'tips'], [$b['type'], $b['pillar']], 'an unknown pillar falls back to the kind\'s');
        $this->assertSame(['One', 'Two', 'Three'], $b['words']['points']);
        $this->assertSame(['quote' => 'A line worth saving.', 'name' => 'anee.io', 'quoteType' => 'original'], $c['words']);

        Http::assertSent(function (Request $r) {
            $content = $r['messages'][0]['content'];

            return str_contains($r->url(), 'api.anthropic.com') && $content[0]['type'] === 'image' && $content[0]['source']['media_type'] === 'image/jpeg'
                && str_contains($content[1]['text'], 'Why farmers should test the soil first') && ! str_contains($r['system'], 'Pagulayan');
        });

        $this->actingAs($this->admin())->postJson(route('studio-make.ideas'), ['brandId' => $this->brand()->id, 'brief' => 'x'])->assertStatus(422);
    }

    public function test_without_an_ai_key_the_maker_says_where_to_add_one(): void
    {
        $this->actingAs($this->admin())->postJson(route('studio-make.ideas'), ['brandId' => $this->brand()->id, 'brief' => 'A post about rain'])
            ->assertStatus(422)->assertJsonPath('message', 'Add an AI key (Claude, OpenAI or Gemini) in Studio > Settings first.');
    }

    public function test_captions_come_two_at_a_time_or_one_rewritten(): void
    {
        StudioSetting::put('ai.claude.key', 'sk-ant-test', true);
        $answer = fn (array $json) => ['content' => [['type' => 'text', 'text' => json_encode($json)]], 'stop_reason' => 'end_turn'];
        Http::fake(['api.anthropic.com/*' => Http::sequence()
            ->push($answer(['options' => ["**Hook** line\r\n\r\n\r\nMore", 'Second one']]))
            ->push($answer(['options' => ['Rewritten', 'extra']]))]);
        $this->actingAs($this->admin())->postJson(route('studio-make.captions'), [
            'brandId' => $this->brand()->id, 'platform' => 'instagram', 'brief' => 'Soil tests', 'words' => ['headline' => 'Test the *soil*'],
        ])->assertOk()->assertJsonPath('data.options', ["Hook line\n\nMore", 'Second one']);
        Http::assertSent(fn (Request $r) => str_contains($r['messages'][0]['content'], 'Headline: Test the soil') && str_contains($r['system'], 'Instagram: 120 to 220 words'));

        $this->actingAs($this->admin())->postJson(route('studio-make.captions'), [
            'brandId' => $this->brand('johntugare')->id, 'platform' => 'youtube', 'brief' => 'Soil tests', 'rewrite' => ['text' => 'Old', 'how' => 'shorter'],
        ])->assertOk()->assertJsonPath('data.options', ['Rewritten']);
        Http::assertSent(fn (Request $r) => str_contains($r['system'], 'OWN profile') && str_contains($r['messages'][0]['content'], 'What to change: shorter'));

        $this->actingAs($this->admin())->postJson(route('studio-make.captions'), ['brandId' => $this->brand()->id, 'platform' => 'myspace', 'brief' => 'Soil tests'])->assertStatus(422);
    }

    public function test_facebook_captions_keep_their_lines_emoji_and_a_space_after_each_sentence(): void
    {
        StudioSetting::put('ai.claude.key', 'sk-ant-test', true);
        $answer = fn (array $json) => ['content' => [['type' => 'text', 'text' => json_encode($json)]], 'stop_reason' => 'end_turn'];
        Http::fake(['api.anthropic.com/*' => Http::sequence()->push($answer(['options' => [
            "🌾 Alam mo ba?\n\n\n\nAng ani mo ay nakasalalay sa paghahanda.Ngayon pa lang, magplano na!Sige?\n✅ Linisin ang kanal\n\nSee https://anee.io/Guide.Pdf or www.anee.io/A.Bc, e.g. the U.S. way\n\n#anee",
            'Second',
        ]]))]);
        $options = $this->actingAs($this->admin())->postJson(route('studio-make.captions'), [
            'brandId' => $this->brand()->id, 'platform' => 'facebook', 'brief' => 'Soil tests', 'words' => ['headline' => 'Test the *soil*'],
        ])->assertOk()->json('data.options');
        // lines and blank lines kept (at most one blank line), emoji kept, run-together sentences pulled apart, addresses untouched
        $this->assertSame("🌾 Alam mo ba?\n\nAng ani mo ay nakasalalay sa paghahanda. Ngayon pa lang, magplano na! Sige?\n✅ Linisin ang kanal\n\nSee https://anee.io/Guide.Pdf or www.anee.io/A.Bc, e.g. the U.S. way\n\n#anee", $options[0]);
        // the rule asks for a layout with emoji and empty lines between thoughts
        Http::assertSent(fn (Request $r) => str_contains($r['system'], 'EMPTY LINE between every paragraph') && str_contains($r['system'], 'emoji marker'));
    }

    public function test_saving_makes_a_post_with_a_file_per_platform_and_its_reel(): void
    {
        $admin = $this->admin();
        $photo = $this->photo();
        $reel = $this->reel(['attributions' => ['"Song" by Someone, CC BY 4.0']]);
        $pillar = StudioPostPillar::where('pillarKey', 'tips')->firstOrFail();

        $res = $this->actingAs($admin)->postJson(route('studio-make.save'), [
            'brandId' => $this->brand()->id, 'pillarId' => $pillar->id, 'title' => 'Soil checks', 'template' => 'libtips',
            'words' => ['label' => 'TIPS', 'headline' => 'Three *quick* checks', 'points' => ['One', 'Two', 'Three'], 'junk' => 'x'],
            'mediaId' => $photo->id, 'alt' => 'A field.', 'brief' => 'Soil checks before planting', 'angle' => 'Practical',
            'captions' => ['facebook' => 'FB words', 'instagram' => 'IG words', 'linkedin' => 'LI words', 'youtube' => "Soil checks in 8 seconds\n\nWhy.\n\n#Shorts", 'tiktok' => 'TT words #farm'],
            'reelMediaId' => $reel->id,
        ])->assertOk();
        $post = StudioLibraryPost::findOrFail($res->json('data.id'));
        $this->assertSame(route('studio-posts.item', ['id' => $post->id]), $res->json('data.url'));
        $this->assertSame(['ai', 'libtips', $photo->id, $pillar->id], [$post->source, $post->template, $post->photoMediaId, $post->pillarId]);
        $this->assertSame(['label' => 'TIPS', 'headline' => 'Three *quick* checks', 'points' => ['One', 'Two', 'Three']], $post->words);
        $this->assertStringContainsString('Soil checks before planting', $post->thinking);

        // the photo files (reels are not among them), the missing captions written from the others
        $files = $post->files()->get()->keyBy('platform');
        $this->assertSame(['facebook', 'instagram', 'linkedin', 'pinterest', 'reddit'], $files->keys()->all());
        $this->assertSame(['FB words', 'IG words', 'LI words'], [$files['facebook']->caption, $files['instagram']->caption, $files['linkedin']->caption]);
        $this->assertNotEmpty($files['pinterest']->caption);
        $this->assertTrue($files->every(fn ($f) => $f->kind === 'photo'));

        $reels = $post->reels()->get()->keyBy('platform');
        $this->assertSame(['facebook', 'instagram', 'youtube', 'tiktok'], $reels->keys()->all());
        $this->assertTrue($reels->every(fn ($f) => $f->mediaId === $reel->id && $f->kind === 'reel' && $f->isReel()));
        $this->assertSame(['FB words', 'IG words', 'TT words #farm'], [$reels['facebook']->caption, $reels['instagram']->caption, $reels['tiktok']->caption]);
        $this->assertStringStartsWith('Soil checks in 8 seconds', $reels['youtube']->caption);

        // its page shows the reel with its music credit
        $json = $this->actingAs($admin)->getJson(route('studio-posts.item', ['id' => $post->id, 'json' => 1]))->assertOk()->json('data.post');
        $this->assertSame($reel->id, $json['reel']['mediaId']);
        $this->assertSame(['"Song" by Someone, CC BY 4.0'], $json['reel']['credits']);
        $this->assertCount(4, $json['reel']['files']);
        $this->assertCount(5, $json['files']);
        $this->assertTrue(collect($this->actingAs($admin)->getJson(route('studio-posts.data', ['brandId' => $this->brand()->id]))->json('data.posts'))->firstWhere('id', $post->id)['reel']);

        // refused: a caption too long, a video that is not yours, no headline
        $base = ['brandId' => $this->brand()->id, 'pillarId' => $pillar->id, 'title' => 'T', 'template' => 'libtop', 'words' => ['headline' => 'Hi']];
        $this->actingAs($admin)->postJson(route('studio-make.save'), $base + ['captions' => ['instagram' => str_repeat('a', 2201)]])->assertStatus(422);
        $other = $this->media('video', 100, ['usersId' => $this->admin('other@example.test')->id]);
        $this->actingAs($admin)->postJson(route('studio-make.save'), $base + ['reelMediaId' => $other->id])->assertStatus(422);
        $this->actingAs($admin)->postJson(route('studio-make.save'), array_merge($base, ['words' => ['label' => 'ONLY']]))->assertStatus(422);
        $this->actingAs($admin)->postJson(route('studio-make.save'), array_merge($base, ['template' => '../x']))->assertStatus(422);
    }

    public function test_the_designer_opens_inside_the_maker_with_no_project(): void
    {
        $admin = $this->admin();
        $this->assertArrayHasKey('designEmbed', $this->actingAs($admin)->get(route('studio-make.index'))->assertOk()->viewData('config')['routes']);
        // ?embed=1: no start screen, no project (an id is ignored), the page without its sidebar and top bar
        $project = \App\Models\StudioProject::create(['usersId' => $admin->id, 'kind' => 'design', 'name' => 'Other', 'presetKey' => 'ig_portrait', 'width' => 1080, 'height' => 1350, 'fps' => 30, 'durationMs' => 0, 'delete_status' => 'active']);
        $res = $this->actingAs($admin)->get(route('studio-design.index', ['embed' => 1, 'id' => $project->id]))->assertOk()->assertSee('studio-embed', false);
        $config = $res->viewData('config');
        $this->assertTrue($config['embed']);
        $this->assertNull($config['project']);
        // the plain designer is unchanged
        $config = $this->actingAs($admin)->get(route('studio-design.index', ['id' => $project->id]))->assertOk()->assertDontSee('studio-embed', false)->viewData('config');
        $this->assertFalse($config['embed']);
        $this->assertSame($project->id, $config['project']['id']);
    }

    public function test_a_design_edited_in_the_designer_becomes_each_files_own_design(): void
    {
        $admin = $this->admin();
        $photo = $this->photo();
        $pillar = StudioPostPillar::where('pillarKey', 'tips')->firstOrFail();
        $doc = ['version' => 2, 'width' => 1080, 'height' => 1350, 'sizeKey' => 'ig_portrait', 'template' => 'libtop', 'brandId' => 999, 'bg' => ['fill' => 'primary', 'mediaId' => $photo->id],
            'layers' => [['id' => 'h1', 'type' => 'text', 'role' => 'headline', 'text' => 'Moved *by hand*', 'x' => 0.1, 'y' => 0.62, 'w' => 0.8, 'size' => 90]]];
        $png = 'data:image/jpeg;base64,' . base64_encode((string) file_get_contents(Storage::disk('public')->path($photo->path)));

        $res = $this->actingAs($admin)->postJson(route('studio-make.save'), [
            'brandId' => $this->brand()->id, 'pillarId' => $pillar->id, 'title' => 'Edited', 'template' => 'libtop',
            'words' => ['headline' => 'Moved *by hand*'], 'mediaId' => $photo->id, 'captions' => ['facebook' => 'FB'],
            'doc' => json_encode($doc), 'thumbs' => ['facebook' => $png, 'pinterest' => 'not a picture'],
        ])->assertOk();
        $post = StudioLibraryPost::findOrFail($res->json('data.id'));
        $files = $post->files()->with('project')->get()->keyBy('platform');
        $this->assertSame(['facebook', 'instagram', 'linkedin', 'pinterest', 'reddit'], $files->keys()->all());
        foreach ($files as $platform => $file) {
            $this->assertNotNull($file->project, $platform . ' has its own design');
            $size = config('studio.design_sizes.' . $file->sizeKey);
            $saved = $file->project->timelineArray();
            $this->assertSame([$size['width'], $size['height'], $file->sizeKey, $this->brand()->id], [$saved['width'], $saved['height'], $saved['sizeKey'], $saved['brandId']]);
            $this->assertSame('Moved *by hand*', $saved['layers'][0]['text']);
            $this->assertSame(['design', $file->sizeKey, $this->brand()->id], [$file->project->kind, $file->project->presetKey, $file->project->brandId]);
        }
        $this->assertNotSame($files['facebook']->projectId, $files['instagram']->projectId);
        $this->assertSame(1000, $files['pinterest']->project->timelineArray()['width']);
        // the small pictures: Facebook's was kept, the one that was not a picture was not
        $this->assertNotNull($files['facebook']->project->thumbPath);
        Storage::disk('public')->assertExists($files['facebook']->project->thumbPath);
        $this->assertNull($files['pinterest']->project->thumbPath);
        // the post page and the library show the edited design
        $json = $this->actingAs($admin)->getJson(route('studio-posts.item', ['id' => $post->id, 'json' => 1]))->assertOk()->json('data.post');
        $this->assertSame('Moved *by hand*', collect($json['files'])->firstWhere('platform', 'facebook')['doc']['layers'][0]['text']);
        $card = collect($this->actingAs($admin)->getJson(route('studio-posts.data', ['brandId' => $this->brand()->id]))->json('data.posts'))->firstWhere('id', $post->id);
        $this->assertTrue($card['edited']);

        // refused: a design that is not one
        $base = ['brandId' => $this->brand()->id, 'pillarId' => $pillar->id, 'title' => 'T', 'template' => 'libtop', 'words' => ['headline' => 'Hi']];
        $this->actingAs($admin)->postJson(route('studio-make.save'), $base + ['doc' => '{"no":"layers"}'])->assertStatus(422);
        $this->actingAs($admin)->postJson(route('studio-make.save'), $base + ['doc' => 'not json'])->assertStatus(422);
        $this->assertSame(1, StudioLibraryPost::where('title', 'Edited')->count());
    }

    public function test_a_post_page_makes_its_reel_again_removes_it_and_schedules_it(): void
    {
        $admin = $this->admin();
        $post = StudioLibraryPost::create(['usersId' => $admin->id, 'brandId' => $this->brand()->id, 'pillarId' => StudioPostPillar::first()->id, 'title' => 'Rain *tips*',
            'template' => 'libtop', 'words' => ['headline' => 'Plant before the *rain*'], 'source' => 'manual', 'delete_status' => 'active']);
        StudioPostLibrary::makeFiles($post, ['facebook' => "Plant now.\n\nThe rains are near. #anee #farm", 'instagram' => 'IG caption #anee #rain #farm'], StudioPostLibrary::filePlatforms($this->brand()));
        $first = $this->reel();

        $data = $this->actingAs($admin)->postJson(route('studio-posts.action'), ['id' => $post->id, 'action' => 'reel', 'mediaId' => $first->id])->assertOk()->json('data');
        $byP = collect($data['reel']['files'])->keyBy('platform');
        $this->assertSame(['facebook', 'instagram', 'youtube', 'tiktok'], $byP->keys()->all());
        $this->assertSame("Plant now.\n\nThe rains are near. #anee #farm", $byP['facebook']['caption'], 'Facebook Reels take the Facebook caption');
        $this->assertStringContainsString('#Shorts', $byP['youtube']['caption']);
        $this->assertLessThanOrEqual(310, mb_strlen($byP['tiktok']['caption']));

        // made again: the new video, the captions given kept
        $second = $this->reel(['coverMs' => 2500]);
        $data = $this->actingAs($admin)->postJson(route('studio-posts.action'), ['id' => $post->id, 'action' => 'reel', 'mediaId' => $second->id, 'captions' => ['tiktok' => 'My TikTok words']])->assertOk()->json('data');
        $this->assertSame($second->id, $data['reel']['mediaId']);
        $this->assertSame('My TikTok words', collect($data['reel']['files'])->firstWhere('platform', 'tiktok')['caption']);
        $this->assertSame(4, StudioLibraryFile::where('postId', $post->id)->where('kind', 'reel')->where('delete_status', 'active')->count());

        // a reel caption saves with the post; scheduling it is recorded on its file
        $yt = StudioLibraryFile::where('postId', $post->id)->where('platform', 'youtube')->where('kind', 'reel')->firstOrFail();
        $this->actingAs($admin)->postJson(route('studio-posts.save'), ['id' => $post->id, 'title' => 'Rain', 'pillarId' => $post->pillarId, 'words' => ['headline' => 'Plant before the *rain*'],
            'files' => [['id' => $yt->id, 'caption' => "Plant before the rain\n\nNow. #Shorts"]]])->assertOk();
        $this->assertSame("Plant before the rain\n\nNow. #Shorts", $yt->fresh()->caption);
        $sp = StudioPost::create(['usersId' => $admin->id, 'brandId' => $this->brand()->id, 'mediaId' => $second->id, 'caption' => 'x', 'status' => 'scheduled', 'delete_status' => 'active']);
        $this->actingAs($admin)->postJson(route('studio-posts.action'), ['id' => $post->id, 'action' => 'scheduled', 'media' => [$yt->id => $second->id], 'postFor' => [$yt->id => $sp->id]])->assertOk();
        $this->assertSame($sp->id, $yt->fresh()->lastPostId);
        $this->assertSame(1, (int) $post->fresh()->timesScheduled);

        // a copy shares the reel
        $copy = $this->actingAs($admin)->postJson(route('studio-posts.action'), ['id' => $post->id, 'action' => 'duplicate'])->assertOk()->json('data');
        $this->assertSame(4, StudioLibraryPost::findOrFail($copy['id'])->reels()->count());

        // refused: not a video, not yours; a company with no reel platform
        $this->actingAs($admin)->postJson(route('studio-posts.action'), ['id' => $post->id, 'action' => 'reel', 'mediaId' => $this->media('image')->id])->assertStatus(422);
        $this->brand()->update(['platforms' => ['linkedin', 'pinterest']]);
        $this->actingAs($admin)->postJson(route('studio-posts.action'), ['id' => $post->id, 'action' => 'reel', 'mediaId' => $second->id])->assertStatus(422);
        $this->assertNull($this->actingAs($admin)->getJson(route('studio-posts.item', ['id' => $post->id, 'json' => 1]))->json('data.post.reel'), 'no reel platform: no reel shown');
        $this->brand()->update(['platforms' => ['facebook', 'instagram', 'youtube', 'tiktok']]);

        $data = $this->actingAs($admin)->postJson(route('studio-posts.action'), ['id' => $post->id, 'action' => 'removeReel'])->assertOk()->json('data');
        $this->assertNull($data['reel']);
        $this->assertSame(0, $post->reels()->count());
        $this->assertSame('active', $second->fresh()->delete_status, 'the video stays in the library');
    }

    public function test_john_tugares_reel_goes_to_his_facebook_and_instagram_only(): void
    {
        $admin = $this->admin();
        $jt = $this->brand('johntugare');
        $post = StudioLibraryPost::create(['usersId' => $admin->id, 'brandId' => $jt->id, 'pillarId' => StudioPostPillar::first()->id, 'title' => 'A lesson',
            'template' => 'libtop', 'words' => ['headline' => 'One *lesson*'], 'source' => 'ai', 'delete_status' => 'active']);
        StudioPostLibrary::makeFiles($post, ['facebook' => 'Mine', 'instagram' => 'Mine IG', 'linkedin' => 'Mine LI'], StudioPostLibrary::filePlatforms($jt));
        $data = $this->actingAs($admin)->postJson(route('studio-posts.action'), ['id' => $post->id, 'action' => 'reel', 'mediaId' => $this->reel()->id])->assertOk()->json('data');
        $this->assertSame(['facebook', 'instagram'], collect($data['reel']['files'])->pluck('platform')->all());
    }

    public function test_an_upload_keeps_a_reels_cover_frame(): void
    {
        $res = $this->actingAs($this->admin())->postJson(route('studio-upload.start'), [
            'kind' => 'video', 'name' => 'reel.mp4', 'mime' => 'video/mp4', 'size' => 1000, 'source' => 'export',
            'meta' => ['presetKey' => 'story', 'coverMs' => '3100', 'evil' => 'x'],
        ])->assertOk();
        $media = StudioMedia::latest('id')->firstOrFail();
        $this->assertSame(3100, $media->meta['coverMs']);
        $this->assertArrayNotHasKey('evil', (array) $media->meta);
        $this->assertNotEmpty($res->json('data.uploadKey'));
    }
}
