<?php

namespace Tests\Feature\Studio;

use App\Models\StudioAccount;
use App\Models\StudioLibraryFile;
use App\Models\StudioLibraryPost;
use App\Models\StudioMedia;
use App\Models\StudioPost;
use App\Models\StudioPostPillar;
use App\Models\StudioPostTarget;
use App\Models\StudioProject;
use App\Models\User;

/**
 * 2026-12-10: "i don't see the posts i already exported in the studio editor.
 * please have a module for that so that i can download it and schedule it
 * individually." Studio > Exports (StudioExportsController) lists every
 * finished file (studio_media, source export) of the admin, newest first,
 * with where it was made, its company, whether it is scheduled or out, and
 * a download and a schedule link for each.
 */
class StudioExportsTest extends StudioTestCase
{
    private function project(string $name, array $over = []): StudioProject
    {
        return StudioProject::create(array_merge(['usersId' => $this->admin()->id, 'name' => $name, 'presetKey' => 'tiktok', 'width' => 1080, 'height' => 1920,
            'fps' => 30, 'durationMs' => 0, 'delete_status' => 'active'], $over));
    }

    private function export(string $kind, string $name, array $over = []): StudioMedia
    {
        return $this->media($kind, 1500, array_merge(['name' => $name], $over));
    }

    private function schedulePost(StudioMedia $m, string $status, array $over = []): StudioPost
    {
        return StudioPost::create(array_merge(['usersId' => $this->admin()->id, 'brandId' => $this->brand()->id, 'mediaId' => $m->id, 'caption' => 'A post about ' . $m->name,
            'status' => $status, 'scheduledAt' => now('Asia/Manila')->addDay(), 'delete_status' => 'active'], $over));
    }

    private function target(StudioPost $p, string $platform, string $status, array $over = []): StudioPostTarget
    {
        $acc = StudioAccount::where('brandId', $p->brandId)->where('platform', $platform)->first() ?? $this->account($platform, ['brandId' => $p->brandId]);

        return StudioPostTarget::create(array_merge(['postId' => $p->id, 'accountId' => $acc->id, 'platform' => $platform, 'status' => $status, 'delete_status' => 'active'], $over));
    }

    private function data(array $query = [], ?User $as = null): array
    {
        return $this->actingAs($as ?? $this->admin())->getJson(route('studio-exports.data', $query))->assertOk()->assertJsonPath('success', true)->json('data');
    }

    private function row(array $d, int $id): ?array
    {
        return collect($d['items'])->firstWhere('id', $id);
    }

    /** Six exports of different kinds and states, plus files that must not show. */
    private function seedExports(): array
    {
        $anee = $this->brand('aneeio');
        $jt = $this->brand('johntugare');
        $video = $this->project('Rice trivia', ['brandId' => $anee->id]);
        $design = $this->project('Soil tips', ['kind' => 'design', 'presetKey' => 'ig_portrait', 'width' => 1080, 'height' => 1350, 'brandId' => $jt->id]);

        $v1 = $this->export('video', 'Rice-trivia.mp4', ['projectId' => $video->id, 'meta' => ['presetKey' => 'tiktok', 'attributions' => ['"Carefree" by Kevin MacLeod (incompetech.com)']]]);
        $v2 = $this->export('video', 'Rice-trivia.mp4', ['projectId' => $video->id, 'meta' => ['presetKey' => 'tiktok']]);
        $frame = $this->export('image', 'Rice-trivia-frame.jpg', ['projectId' => $video->id]);
        $img = $this->export('image', 'John-Tugare-Soil-tips.jpg', ['projectId' => $design->id, 'width' => 1080, 'height' => 1350, 'durationMs' => null, 'meta' => ['presetKey' => 'ig_portrait']]);

        $lib = StudioLibraryPost::create(['usersId' => $this->admin()->id, 'brandId' => $anee->id, 'pillarId' => StudioPostPillar::where('pillarKey', 'educational')->value('id'),
            'title' => 'Plant before the rain', 'template' => 'libtop', 'words' => ['headline' => 'Plant'], 'source' => 'manual', 'delete_status' => 'active']);
        $reel = $this->export('video', 'Plant-before-the-rain-reel.mp4', ['meta' => ['presetKey' => 'story', 'coverMs' => 1200]]);
        StudioLibraryFile::create(['usersId' => $this->admin()->id, 'postId' => $lib->id, 'platform' => 'facebook', 'kind' => 'reel', 'sizeKey' => 'reel', 'mediaId' => $reel->id, 'delete_status' => 'active']);
        $loose = $this->export('image', 'Loose-photo.jpg');

        // not exports, not ready, deleted, someone else's: never listed
        $this->media('video', 1500, ['source' => 'upload', 'name' => 'my-upload.mp4']);
        $this->media('video', 1500, ['status' => 'uploading', 'name' => 'half.mp4']);
        $this->media('video', 1500, ['delete_status' => 'deleted', 'name' => 'gone.mp4']);
        $this->media('audio', 1500, ['name' => 'sound.mp3']);
        $other = $this->admin('other@example.test');
        $this->media('video', 1500, ['usersId' => $other->id, 'name' => 'theirs.mp4']);

        // v2 is scheduled to Facebook + Instagram, v1 went out on Facebook, the design failed on LinkedIn
        $p2 = $this->schedulePost($v2, 'scheduled', ['scheduledAt' => now('Asia/Manila')->addDays(2)->setTime(15, 0)]);
        $this->target($p2, 'facebook', 'scheduled');
        $this->target($p2, 'instagram', 'scheduled');
        $p1 = $this->schedulePost($v1, 'published', ['scheduledAt' => now('Asia/Manila')->subDay(), 'publishedAt' => now('Asia/Manila')->subDay()->setTime(9, 30)]);
        $this->target($p1, 'facebook', 'published', ['externalUrl' => 'https://www.facebook.com/111_1', 'publishedAt' => now('Asia/Manila')->subDay()]);
        $pf = $this->schedulePost($img, 'failed', ['brandId' => $jt->id]);
        $this->target($pf, 'linkedin', 'failed', ['lastError' => 'The LinkedIn sign-in expired.']);
        // a canceled post does not count
        $this->schedulePost($frame, 'canceled');

        return compact('anee', 'jt', 'video', 'design', 'v1', 'v2', 'frame', 'img', 'reel', 'loose', 'lib', 'p1', 'p2', 'pf');
    }

    public function test_the_page_needs_a_login_and_shows_the_companies_and_filters(): void
    {
        $this->get(route('studio-exports.index'))->assertRedirect();

        $this->actingAs($this->admin())->get(route('studio-exports.index', ['state' => 'new']))->assertOk()
            ->assertSee('STUDIO_EXPORTS', false)->assertSee('exList', false)
            ->assertSee('studio-app/js/studio-exports.js', false)->assertSee('studio-app/css/studio-exports.css', false)
            ->assertSee('anee.io')->assertSee('John Tugare')->assertSee('Video editor')->assertSee('Post designer')
            ->assertSee('Not scheduled yet')->assertSee(route('studio-exports.index'), false);
    }

    public function test_it_lists_every_export_of_the_admin_newest_first_with_where_it_was_made_and_its_state(): void
    {
        $s = $this->seedExports();
        $d = $this->data();

        $this->assertSame(6, $d['total']);
        $this->assertSame([$s['loose']->id, $s['reel']->id, $s['img']->id, $s['frame']->id, $s['v2']->id, $s['v1']->id], array_column($d['items'], 'id'));
        $this->assertFalse($d['hasMore']);

        $v1 = $this->row($d, $s['v1']->id);
        $this->assertSame('editor', $v1['made']);
        $this->assertSame('Video editor', $v1['madeLabel']);
        $this->assertSame('TikTok', $v1['preset']);
        $this->assertSame(['id' => $s['anee']->id, 'name' => 'anee.io'], $v1['brand']);
        $this->assertSame('Rice trivia', $v1['project']['name']);
        $this->assertTrue($v1['project']['older'], 'v2 is a newer export of the same project');
        $this->assertSame('posted', $v1['state']);
        $this->assertEquals(['new' => false, 'scheduled' => false, 'posted' => true, 'problem' => false], $v1['flags']);
        $this->assertSame(['"Carefree" by Kevin MacLeod (incompetech.com)'], $v1['credits']);
        $this->assertSame('https://www.facebook.com/111_1', $v1['posts'][0]['targets'][0]['url']);
        $this->assertStringContainsString('download=1', $v1['download']);
        $this->assertStringContainsString('media=' . $s['v1']->id, $v1['schedule']);
        $this->assertStringContainsString('brand=' . $s['anee']->id, $v1['schedule']);
        $this->assertArrayNotHasKey('haystack', $v1);

        $v2 = $this->row($d, $s['v2']->id);
        $this->assertFalse($v2['project']['older']);
        $this->assertSame('scheduled', $v2['state']);
        $this->assertStringStartsWith('for ', $v2['stateWhen']);
        $this->assertSame(['facebook', 'instagram'], array_column($v2['platforms'], 'platform'));
        $this->assertStringContainsString('post=' . $s['p2']->id, $v2['posts'][0]['open']);

        $frame = $this->row($d, $s['frame']->id);
        $this->assertSame('Video editor · photo', $frame['madeLabel']);
        $this->assertFalse($frame['project']['older'], 'a photo of a project is not an older version of its video');
        $this->assertSame('new', $frame['state'], 'a canceled post does not count');
        $this->assertSame([], $frame['posts']);

        $img = $this->row($d, $s['img']->id);
        $this->assertSame('design', $img['made']);
        $this->assertSame('Instagram portrait', $img['preset']);
        $this->assertSame('John Tugare', $img['brand']['name']);
        $this->assertSame('problem', $img['state']);
        $this->assertSame('The LinkedIn sign-in expired.', $img['posts'][0]['targets'][0]['error']);

        $reel = $this->row($d, $s['reel']->id);
        $this->assertSame('reel', $reel['made']);
        $this->assertSame('anee.io', $reel['brand']['name'], 'from its Post library post');
        $this->assertSame('Plant before the rain', $reel['post']['title']);
        $this->assertNull($reel['project']);

        $loose = $this->row($d, $s['loose']->id);
        $this->assertSame('library', $loose['made']);
        $this->assertNull($loose['brand']);
        $this->assertStringNotContainsString('brand=', $loose['schedule']);

        $this->assertSame(['all' => 6, 'editor' => 3, 'design' => 1, 'reel' => 1, 'library' => 1], $d['counts']['made']);
        $this->assertSame(['all' => 6, 'new' => 3, 'scheduled' => 1, 'posted' => 1, 'problem' => 1], $d['counts']['state']);
    }

    public function test_the_filters(): void
    {
        $s = $this->seedExports();

        $ids = fn (array $q) => array_column($this->data($q)['items'], 'id');
        $this->assertSame([$s['img']->id], $ids(['brand' => $s['jt']->id]));
        $this->assertSame([$s['loose']->id], $ids(['brand' => 'none']));
        $this->assertSame([$s['frame']->id, $s['v2']->id, $s['v1']->id], $ids(['made' => 'editor']));
        $this->assertSame([$s['reel']->id, $s['v2']->id, $s['v1']->id], $ids(['kind' => 'video']));
        $this->assertSame([$s['loose']->id, $s['reel']->id, $s['frame']->id], $ids(['state' => 'new']));
        $this->assertSame([$s['v2']->id], $ids(['state' => 'scheduled']));
        $this->assertSame([$s['v1']->id], $ids(['state' => 'posted']));
        $this->assertSame([$s['img']->id], $ids(['state' => 'problem']));
        $this->assertSame([$s['reel']->id], $ids(['q' => 'before the rain']), 'the Post library title is searched too');
        $this->assertSame([$s['frame']->id, $s['v2']->id, $s['v1']->id], $ids(['q' => 'rice']));
        $this->assertSame([$s['frame']->id, $s['v2']->id, $s['v1']->id], $ids(['project' => $s['video']->id]));

        // the chips count what the other filters leave
        $d = $this->data(['state' => 'new']);
        $this->assertSame(['all' => 3, 'editor' => 1, 'design' => 0, 'reel' => 1, 'library' => 1], $d['counts']['made']);
        $d = $this->data(['made' => 'editor']);
        $this->assertSame(['all' => 3, 'new' => 1, 'scheduled' => 1, 'posted' => 1, 'problem' => 0], $d['counts']['state']);

        // nonsense is ignored, never an error
        $this->assertSame(6, $this->data(['made' => 'x', 'kind' => 'audio', 'state' => 'y', 'brand' => 'abc'])['total']);

        // someone else sees none of it
        $this->assertSame(0, $this->data([], $this->admin('other2@example.test'))['total']);
    }

    public function test_a_deleted_project_still_names_where_it_came_from_and_long_lists_page(): void
    {
        $p = $this->project('Old one');
        $m = $this->export('video', 'Old-one.mp4', ['projectId' => $p->id]);
        $p->update(['delete_status' => 'deleted']);
        $row = $this->row($this->data(), $m->id);
        $this->assertSame('Old one', $row['project']['name']);
        $this->assertNull($row['project']['url'], 'a deleted project cannot be opened');

        for ($i = 0; $i < 40; $i++) {
            $this->export('image', 'Photo ' . $i . '.jpg');
        }
        $first = $this->data();
        $this->assertSame(41, $first['total']);
        $this->assertCount(36, $first['items']);
        $this->assertTrue($first['hasMore']);
        $second = $this->data(['page' => 2]);
        $this->assertCount(5, $second['items']);
        $this->assertFalse($second['hasMore']);
        $this->assertSame($m->id, end($second['items'])['id']);
    }

    public function test_the_scheduler_opens_a_post_from_the_exports_page_and_the_studio_links_to_it(): void
    {
        $s = $this->seedExports();
        $this->actingAs($this->admin())->get(route('studio-scheduler.index', ['post' => $s['p1']->id]))->assertOk()
            ->assertSee('"prePost":' . $s['p1']->id, false);
        $theirs = StudioPost::create(['usersId' => $this->admin('other@example.test')->id, 'brandId' => $s['anee']->id, 'caption' => 'x', 'status' => 'draft', 'delete_status' => 'active']);
        $this->actingAs($this->admin())->get(route('studio-scheduler.index', ['post' => $theirs->id]))->assertOk()
            ->assertSee('"prePost":null', false);

        // Create page: the Exports button and each exported project's "All its exports"
        $s['video']->update(['lastExportId' => $s['v2']->id]);
        $this->actingAs($this->admin())->get(route('studio.index'))->assertOk()
            ->assertSee(route('studio-exports.index'), false)
            ->assertSee(route('studio-exports.index', ['project' => $s['video']->id]), false);
        // the editor knows the address (its Export menu and finished window link to it)
        $this->actingAs($this->admin())->get(route('studio-editor.index', ['id' => $s['video']->id]))->assertOk()
            ->assertSee('"exports":', false);
    }
}
