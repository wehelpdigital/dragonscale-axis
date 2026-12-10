<?php

namespace Tests\Feature\Studio;

use App\Models\MeetRecording;
use App\Models\StudioLibraryFile;
use App\Models\StudioLibraryPost;
use App\Models\StudioMedia;
use App\Models\StudioPost;
use App\Models\StudioPostPillar;
use App\Models\StudioProject;
use App\Models\User;
use App\Services\Studio\StudioMediaUses;
use Illuminate\Support\Facades\Storage;

/**
 * 2026-12-10: "also add a media library feature so that i can delete videos
 * and photos that are not used anymore." Studio > Media library
 * (StudioMediaLibraryController) shows every file with where it is used
 * (StudioMediaUses), deletes one or many into Recently deleted (30 days, put
 * back or delete forever), and studio:media-purge removes the bytes of files
 * deleted over 30 days ago (StudioMediaTrash). Files a post on its way or a
 * Meet recording uses are never deleted.
 */
class StudioMediaLibraryTest extends StudioTestCase
{
    private function project(string $name, array $timeline, array $over = []): StudioProject
    {
        return StudioProject::create(array_merge(['usersId' => $this->admin()->id, 'name' => $name, 'presetKey' => 'tiktok', 'width' => 1080, 'height' => 1920,
            'fps' => 30, 'durationMs' => 0, 'timeline' => json_encode($timeline), 'delete_status' => 'active'], $over));
    }

    private function file(string $kind, string $name, int $bytes = 1500, array $over = []): StudioMedia
    {
        return $this->media($kind, $bytes, array_merge(['name' => $name, 'source' => 'upload'], $over));
    }

    private function postFor(StudioMedia $m, string $status, array $over = []): StudioPost
    {
        return StudioPost::create(array_merge(['usersId' => $this->admin()->id, 'brandId' => $this->brand()->id, 'mediaId' => $m->id, 'caption' => 'x',
            'status' => $status, 'scheduledAt' => now('Asia/Manila')->addDay(), 'delete_status' => 'active'], $over));
    }

    private function data(array $query = [], ?User $as = null): array
    {
        return $this->actingAs($as ?? $this->admin())->getJson(route('studio-media-library.data', $query))->assertOk()->assertJsonPath('success', true)->json('data');
    }

    private function act(string $action, array $ids, ?User $as = null)
    {
        return $this->actingAs($as ?? $this->admin())->postJson(route('studio-media-library.action'), ['action' => $action, 'ids' => $ids]);
    }

    private function row(array $d, int $id): ?array
    {
        return collect($d['items'])->firstWhere('id', $id);
    }

    /** One file for every kind of use, and some that nothing needs. */
    private function seedFiles(): array
    {
        $f = [];
        $f['inVideo'] = $this->file('video', 'clip-in-project.mp4', 5000);
        $f['inDesign'] = $this->file('image', 'photo-in-design.jpg', 800);
        $f['scheduled'] = $this->file('video', 'scheduled.mp4', 3000, ['source' => 'export']);
        $f['draft'] = $this->file('video', 'draft.mp4');
        $f['failed'] = $this->file('video', 'failed.mp4');
        $f['posted'] = $this->file('video', 'posted.mp4', 9000, ['source' => 'export']);
        $f['export'] = $this->file('video', 'latest-export.mp4', 2000, ['source' => 'export']);
        $f['libPhoto'] = $this->file('image', 'library-photo.jpg', 700, ['source' => 'stock']);
        $f['libReel'] = $this->file('video', 'library-reel.mp4', 4000, ['source' => 'export']);
        $f['libDrawn'] = $this->file('image', 'drawn-for-facebook.jpg', 600, ['source' => 'export']);
        $f['free'] = $this->file('video', 'old-take.mp4', 20000, ['source' => 'record']);
        $f['freeSound'] = $this->file('audio', 'old-music.mp3', 1000, ['source' => 'library']);
        $f['inDeletedProject'] = $this->file('image', 'in-a-deleted-project.jpg', 500);

        $this->project('Rice trivia', ['tracks' => [['id' => 't_main', 'type' => 'main', 'items' => [['id' => 'i1', 'type' => 'video', 'mediaId' => $f['inVideo']->id]]]]],
            ['lastExportId' => $f['export']->id]);
        $this->project('Soil tips', ['bg' => ['mediaId' => (string) $f['inDesign']->id], 'layers' => []], ['kind' => 'design', 'presetKey' => 'ig_portrait']);
        $this->project('Gone', ['layers' => [['type' => 'image', 'mediaId' => $f['inDeletedProject']->id]]], ['kind' => 'design', 'delete_status' => 'deleted']);

        $this->postFor($f['scheduled'], 'scheduled');
        $this->postFor($f['draft'], 'draft', ['scheduledAt' => null]);
        $this->postFor($f['failed'], 'failed');
        $this->postFor($f['posted'], 'published', ['publishedAt' => now('Asia/Manila')->subDay()]);
        $this->postFor($f['free'], 'canceled');

        $lib = StudioLibraryPost::create(['usersId' => $this->admin()->id, 'brandId' => $this->brand()->id, 'pillarId' => StudioPostPillar::where('pillarKey', 'educational')->value('id'),
            'title' => 'Plant before the rain', 'template' => 'libtop', 'words' => ['headline' => 'Plant'], 'source' => 'manual', 'photoMediaId' => $f['libPhoto']->id, 'delete_status' => 'active']);
        StudioLibraryFile::create(['usersId' => $this->admin()->id, 'postId' => $lib->id, 'platform' => 'facebook', 'kind' => 'reel', 'sizeKey' => 'reel', 'mediaId' => $f['libReel']->id, 'delete_status' => 'active']);
        StudioLibraryFile::create(['usersId' => $this->admin()->id, 'postId' => $lib->id, 'platform' => 'facebook', 'kind' => 'photo', 'sizeKey' => 'ig_portrait', 'mediaId' => $f['libDrawn']->id, 'delete_status' => 'active']);

        // not listed: someone else's, one still uploading, one already deleted long ago and removed for good
        $this->media('video', 1500, ['usersId' => $this->admin('other@example.test')->id, 'name' => 'theirs.mp4']);
        $this->media('video', 1500, ['status' => 'uploading', 'name' => 'half.mp4']);

        return $f;
    }

    public function test_the_page_needs_a_login_and_has_its_parts(): void
    {
        $this->get(route('studio-media-library.index'))->assertRedirect();
        $this->actingAs($this->admin())->get(route('studio-media-library.index', ['view' => 'unused']))->assertOk()
            ->assertSee('STUDIO_MEDIA_LIBRARY', false)->assertSee('mlList', false)
            ->assertSee('studio-app/js/studio-media-library.js', false)->assertSee('studio-app/css/studio-media-library.css', false)
            ->assertSee('Not used')->assertSee('Recently deleted')->assertSee(route('studio-media-library.index'), false);
        // the Create page links to it
        $this->actingAs($this->admin())->get(route('studio.index'))->assertOk()->assertSee('Manage files');
    }

    public function test_every_file_says_where_it_is_used(): void
    {
        $f = $this->seedFiles();
        $d = $this->data();
        $this->assertSame(13, $d['total']);

        $needed = fn (string $k) => $this->row($d, $f[$k]->id)['needed'];
        foreach (['inVideo', 'inDesign', 'scheduled', 'draft', 'failed', 'libPhoto', 'libReel'] as $k) {
            $this->assertTrue($needed($k), $k . ' is needed');
        }
        foreach (['posted', 'export', 'libDrawn', 'free', 'freeSound', 'inDeletedProject'] as $k) {
            $this->assertFalse($needed($k), $k . ' is not needed');
        }

        $this->assertSame('In 1 project', $this->row($d, $f['inVideo']->id)['useLine']);
        $this->assertSame('In the project "Rice trivia"', $this->row($d, $f['inVideo']->id)['uses'][0]['label']);
        $this->assertSame('In the design "Soil tips"', $this->row($d, $f['inDesign']->id)['uses'][0]['label']);
        $this->assertTrue($this->row($d, $f['scheduled']->id)['blocked']);
        $this->assertStringStartsWith('A post on its way', $this->row($d, $f['scheduled']->id)['blockedWhy']);
        $this->assertFalse($this->row($d, $f['draft']->id)['blocked']);
        $this->assertSame('Not used (posted)', $this->row($d, $f['posted']->id)['useLine']);
        $this->assertSame('Not used (the latest export of a project)', $this->row($d, $f['export']->id)['useLine']);
        $this->assertSame('In the Post library', $this->row($d, $f['libReel']->id)['useLine']);
        $this->assertSame('Not used', $this->row($d, $f['free']->id)['useLine'], 'a canceled post does not count');
        $this->assertSame('Not used', $this->row($d, $f['inDeletedProject']->id)['useLine'], 'a deleted project does not count');
        $this->assertStringContainsString('download=1', $this->row($d, $f['free']->id)['download']);
        $this->assertNull($this->row($d, $f['freeSound']->id)['schedule'], 'a sound is not scheduled');

        // the space: 13 files; the 6 not needed take 20000 + 1000 + 9000 + 2000 + 600 + 500
        $this->assertSame(13, $d['stats']['files']);
        $this->assertSame(6, $d['stats']['unused']);
        $this->assertSame(33100, $d['stats']['unusedBytes']);
        $this->assertSame(['all' => 13, 'unused' => 6, 'used' => 7, 'trash' => 0], $d['counts']);
        $this->assertNotContains($f['scheduled']->id, array_column($d['all'], 0), 'Select all never takes a file that cannot be deleted');
        $this->assertCount(12, $d['all']);

        $ids = fn (array $q) => array_column($this->data($q)['items'], 'id');
        $this->assertEqualsCanonicalizing(array_map(fn ($k) => $f[$k]->id, ['posted', 'export', 'libDrawn', 'free', 'freeSound', 'inDeletedProject']), $ids(['view' => 'unused']));
        $this->assertCount(7, $ids(['view' => 'used']));
        $this->assertSame([$f['freeSound']->id], $ids(['kind' => 'audio']));
        $this->assertSame([$f['free']->id], $ids(['source' => 'record']));
        $this->assertSame($f['free']->id, $ids(['sort' => 'big'])[0], 'biggest first');
        $this->assertSame($f['inVideo']->id, $ids(['sort' => 'old'])[0], 'oldest first');
        $this->assertSame([$f['libReel']->id, $f['libPhoto']->id], $ids(['q' => 'library']));
        $this->assertSame(0, $this->data([], $this->admin('nobody@example.test'))['total']);
    }

    public function test_delete_many_put_back_and_delete_forever(): void
    {
        $f = $this->seedFiles();
        $theirs = StudioMedia::where('name', 'theirs.mp4')->first();

        $res = $this->act('delete', [$f['free']->id, $f['inVideo']->id, $f['scheduled']->id, $theirs->id])->assertOk()->json();
        $this->assertSame(2, $res['data']['done']);
        $this->assertSame(25000, $res['data']['bytes']);
        $this->assertSame([$f['scheduled']->id], array_column($res['data']['skipped'], 'id'));
        $this->assertSame('Deleted 2 files; 1 kept.', $res['message']);
        $this->assertSame('deleted', $f['free']->fresh()->delete_status);
        $this->assertSame('active', $f['scheduled']->fresh()->delete_status);
        $this->assertSame('active', $theirs->fresh()->delete_status, 'another admin\'s file is never touched');

        $trash = $this->data(['view' => 'trash']);
        $this->assertEqualsCanonicalizing([$f['free']->id, $f['inVideo']->id], array_column($trash['items'], 'id'));
        $row = $this->row($trash, $f['free']->id);
        $this->assertTrue($row['deleted']);
        $this->assertSame(now('Asia/Manila')->addDays(30)->format('M j, Y'), $row['goneOn']);
        $this->assertStringContainsString('trash=1', $row['url']);
        $this->assertSame(2, $trash['stats']['trash']);
        $this->assertSame(11, $trash['stats']['files']);

        // a file in Recently deleted can still be seen (with trash=1), not otherwise
        $this->actingAs($this->admin())->get(route('studio-media.file', ['id' => $f['free']->id]))->assertNotFound();
        $this->actingAs($this->admin())->get(route('studio-media.file', ['id' => $f['free']->id, 'trash' => 1]))->assertOk();

        // put back
        $this->act('restore', [$f['inVideo']->id])->assertOk()->assertJsonPath('data.done', 1);
        $this->assertSame('active', $f['inVideo']->fresh()->delete_status);

        // delete forever: the bytes go, the row stays marked
        Storage::disk('public')->assertExists($f['free']->path);
        $this->act('forever', [$f['free']->id, $f['posted']->id])->assertOk()
            ->assertJsonPath('data.done', 1)->assertJsonPath('data.skipped.0.id', $f['posted']->id);
        Storage::disk('public')->assertMissing($f['free']->path);
        Storage::disk('public')->assertExists($f['posted']->path);
        $this->assertNotEmpty($f['free']->fresh()->meta['purgedAt']);
        $this->assertSame(0, $this->data(['view' => 'trash'])['total']);
        $this->actingAs($this->admin())->get(route('studio-media.file', ['id' => $f['free']->id, 'trash' => 1]))->assertNotFound();
        $this->act('restore', [$f['free']->id])->assertOk()->assertJsonPath('data.done', 0)->assertJsonPath('data.skipped.0.why', 'It was removed for good.');

        // nonsense
        $this->act('explode', [$f['free']->id])->assertStatus(422);
        $this->act('delete', [])->assertStatus(422);
    }

    public function test_files_deleted_over_30_days_ago_lose_their_bytes(): void
    {
        $old = $this->file('video', 'old.mp4');
        $twin = $this->file('video', 'twin.mp4', 1500, ['path' => $old->path]); // shares the stored file
        $recent = $this->file('video', 'recent.mp4');
        $old->update(['delete_status' => 'deleted']);
        $this->travel(25)->days();
        $recent->update(['delete_status' => 'deleted']);
        $this->travel(6)->days();

        $this->artisan('studio:media-purge --dry-run')->expectsOutputToContain('Would remove 0 file(s)')->assertSuccessful();
        Storage::disk('public')->assertExists($old->path);

        $twin->update(['delete_status' => 'deleted']);
        $twin->forceFill(['meta' => ['purgedAt' => '2026-01-01 00:00:00']])->save(); // the twin went long ago
        $this->artisan('studio:media-purge')->expectsOutputToContain('Removed 1 file(s)')->assertSuccessful();
        Storage::disk('public')->assertMissing($old->path);
        Storage::disk('public')->assertExists($recent->path);
        $this->assertNotEmpty($old->fresh()->meta['purgedAt']);
        $this->assertTrue($old->fresh()->updated_at->lt(now('Asia/Manila')->subDays(30)), 'the time it was deleted stays');

        // the rest go 30 days after their own delete
        $this->travel(25)->days();
        $this->artisan('studio:media-purge')->expectsOutputToContain('Removed 1 file(s)')->assertSuccessful();
        Storage::disk('public')->assertMissing($recent->path);
    }

    public function test_a_meet_recording_keeps_its_files(): void
    {
        (require base_path('database/migrations/2026_12_02_900000_create_meet_tables.php'))->up();
        (require base_path('database/migrations/2026_12_05_100000_add_edit_to_meet_recordings.php'))->up();
        $video = $this->file('video', 'meeting.webm', 1500, ['source' => 'meet']);
        $sound = $this->file('audio', 'meeting-sound.webm', 1500, ['source' => 'meet']);
        MeetRecording::create(['roomId' => 1, 'usersId' => $this->admin()->id, 'title' => 'Weekly call', 'status' => 'ready', 'mediaId' => $video->id, 'audioMediaId' => $sound->id, 'delete_status' => 'active']);

        $uses = StudioMediaUses::forUser($this->admin()->id);
        $this->assertTrue(StudioMediaUses::blocking($uses[$video->id]) !== null);
        $this->assertStringContainsString('Weekly call', $uses[$sound->id][0]['label']);

        $this->act('delete', [$video->id, $sound->id])->assertOk()->assertJsonPath('data.done', 0);
        $this->actingAs($this->admin())->postJson(route('studio-media.action'), ['id' => $video->id, 'action' => 'delete'])->assertStatus(422)
            ->assertJsonPath('message', 'This file cannot be deleted here: the recording of "Weekly call" (delete it in Meet).');

        // deleted some other way, its bytes still stay while the recording uses them
        $video->update(['delete_status' => 'deleted']);
        $this->travel(40)->days();
        $this->artisan('studio:media-purge')->expectsOutputToContain('kept 1')->assertSuccessful();
        Storage::disk('public')->assertExists($video->path);
    }

    public function test_the_single_delete_still_works_and_says_where_the_file_went(): void
    {
        $m = $this->file('image', 'one.jpg');
        $this->actingAs($this->admin())->postJson(route('studio-media.action'), ['id' => $m->id, 'action' => 'delete'])->assertOk()
            ->assertJsonPath('message', 'Removed from your library (Media library > Recently deleted keeps it for 30 days)');
        $this->assertSame([$m->id], array_column($this->data(['view' => 'trash'])['items'], 'id'));
        $this->assertSame([12, 30], StudioMediaUses::idsIn('{"a":{"mediaId":12},"b":[{"mediaId":"30"},{"reelMediaId":30}]}'));
    }
}
